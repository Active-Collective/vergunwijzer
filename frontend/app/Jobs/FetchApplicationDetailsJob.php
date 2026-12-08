<?php

namespace App\Jobs;

use App\Contracts\Zaaksysteem;
use App\Exceptions\QuickScanRequestFailed;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ExternalApiService;
use App\Support\AanvraagBestanden;
use Carbon\Carbon;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FetchApplicationDetailsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 604800;

    /**
     * De application instantie.
     */
    protected Application $application;

    protected bool $historicalRecovery;

    /**
     * Maak een nieuwe job instantie.
     */
    public function __construct(
        Application $application,
        bool $historicalRecovery = false,
    ) {
        $this->application = $application;
        $this->historicalRecovery = $historicalRecovery;
    }

    public function uniqueId(): string
    {
        return (string) $this->application->getKey();
    }

    /**
     * Voer de job uit.
     */
    public function handle(
        ExternalApiService $apiService,
        ApplicationRuleDataRecoveryService $recoveryService,
        Zaaksysteem $zaaksysteem,
    ): bool {
        // Ververs de status live vanuit het zaaksysteem: onze eigen status-kolom kan verouderd zijn (bijv. net
        // geïmporteerd). We proberen de bron ook bij een ingetrokken/afgebroken aanvraag; een 404 maakt
        // de aanvraag dan "niet van toepassing" (zie ApplicationRuleDataRecoveryService::recordFailure).
        if (filled($this->application->dso_number)) {
            $zaaksysteem->updateApplicationByDsoNumber($this->application->dso_number);
            $this->application->refresh();
        }

        if (empty($this->application->dso_number)) {
            // fetchAdditionalApplicationDetails() vereist een int; zonder dso_number
            // (bijv. een import vanuit het zaaksysteem zonder dvlvoaanvraagnr) is er sowieso niets op
            // te vragen, en zonder deze guard crasht de call met een ongevangen
            // TypeError (die extends \Error, niet \Exception, dus de catch-blokken
            // hieronder vangen 'm niet af).
            Log::warning("Details-fetch overgeslagen voor application {$this->application->id}: geen dso_number bekend.");
            $recoveryService->markNotApplicable($this->application);
            $this->application->update(['is_fetching_details' => false]);

            return false;
        }

        try {
            // Haal de extra details op van de externe API
            $details = $apiService->fetchAdditionalApplicationDetails(
                $this->application->dso_number,
                $this->application->id,
            );

            if (! is_string($details) || trim($details) === '') {
                Log::warning("Geen XML-details ontvangen voor application {$this->application->id}");
                Application::find($this->application->id)?->update(['is_fetching_details' => false]);

                return false;
            }

            $file = AanvraagBestanden::pad($this->application->id);

            Storage::disk('local')->put($file, $details);

            // add data from response to the application
            // change xml to array
            $details_array = self::convertXmlToArray($details);
            // Extract vx_* keys
            $vx_keys = [
                'vx_toelichtingLaterAanTeLeverenInformatie',
                'vx_toelichtingNietAanTeLeverenInformatie',
                'vx_toelichtingVerzoek',
                'vx_type',
                'vx_project',
                'vx_projectactiviteiten',
            ];

            $vx_details = [];
            foreach ($vx_keys as $key) {
                if (isset($details_array['imam_verzoek'][$key])) {
                    $vx_details[$key] = $details_array['imam_verzoek'][$key];
                }
            }
            // Save vx details as JSON string in the application_details column
            $this->application->application_details = json_encode($vx_details, JSON_UNESCAPED_UNICODE);

            // if details_array contains imam_verzoek[vx_naam]
            if (isset($details_array['imam_verzoek']) && ! empty($details_array['imam_verzoek']['vx_naam'])) {
                // set the vx_naam to the application
                $this->application->description = $details_array['imam_verzoek']['vx_naam'];
            }

            if (isset($details_array['imam_verzoek']) && ! empty($details_array['imam_verzoek']['vx_indienDatum'])) {
                // set the vx_omschrijving to the application
                $this->application->date = Carbon::parse($details_array['imam_verzoek']['vx_indienDatum'])->format('Y-m-d');
            }

            $this->application->save();
            $recoveryService->markPending($this->application);

            // debug log
            Log::debug('Details saved for application '.$this->application->id.' to '.$file);

            // Dispatch de volgende job voor aanvullende details
            FetchApplicationRuleDataJob::dispatch(
                $this->application,
                $file,
                ! $this->historicalRecovery,
            )
                ->onQueue($this->queue ?? 'default');

            return true;

        } catch (QuickScanRequestFailed $e) {
            $application = Application::find($this->application->id);
            $shouldReport = $application
                ? $recoveryService->recordFailure($application, $e)
                : true;
            if ($shouldReport) {
                report($e);
            }
            Application::find($this->application->id)?->update([
                'is_fetching_details' => false,
            ]);
            Log::warning(
                "Aanvraagdetails niet beschikbaar voor application {$this->application->id}",
                [
                    'quickscan_status' => $e->statusCode,
                    'quickscan_code' => $e->errorCode,
                    'retryable' => $e->retryable,
                ],
            );

            return false;
        } catch (Exception $e) {
            // Log de fout of handel de exception af zoals nodig
            Log::error("Fout bij het ophalen van details voor application {$this->application->id}: ".$e->getMessage());
            Application::find($this->application->id)?->update(['is_fetching_details' => false]);

            return false;
        }
    }

    public static function convertXmlToArray(string $xmlString): array
    {
        // Strip namespaces (imam:, vx:, ic:, gml: etc.)
        $xmlString = preg_replace('/(<\\/?)(\\w+):([^>]+>)/', '$1$2_$3', $xmlString);

        try {
            $xml = simplexml_load_string($xmlString, 'SimpleXMLElement', LIBXML_NOCDATA);
            if (! $xml) {
                throw new Exception('Kon XML niet inlezen');
            }

            $json = json_encode($xml);
            $array = json_decode($json, true);

            return $array;
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
