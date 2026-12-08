<?php

namespace App\Jobs;

use App\Contracts\Zaaksysteem;
use App\Exceptions\QuickScanRequestFailed;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ExternalApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FetchApplicationRuleDataJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 604800;

    /**
     * De application instantie.
     */
    protected Application $application;

    /**
     * De bestandsnaam met de eerste details.
     */
    protected string $detailsFilename;

    protected bool $refreshApplicationFromZaaksysteem;

    /**
     * Maak een nieuwe job instantie.
     */
    public function __construct(
        Application $application,
        string $detailsFilename,
        bool $refreshApplicationFromZaaksysteem = true,
    ) {
        $this->application = $application;
        $this->detailsFilename = $detailsFilename;
        $this->refreshApplicationFromZaaksysteem = $refreshApplicationFromZaaksysteem;
    }

    public function uniqueId(): string
    {
        return (string) $this->application->getKey();
    }

    /**
     * Voer de job uit.
     *
     * @return false
     */
    public function handle(
        ExternalApiService $apiService,
        ApplicationRuleDataRecoveryService $recoveryService,
        Zaaksysteem $zaaksysteem,
    ): bool {
        // Ververs de status live vanuit het zaaksysteem (onze eigen status-kolom kan verouderd zijn, bijv. als deze
        // job via de historical-recovery-queue is gedispatcht zonder eerst FetchApplicationDetailsJob).
        // Een ingetrokken/afgebroken aanvraag proberen we gewoon; een 404 maakt haar "niet van toepassing".
        $zaaksysteem->updateApplicationByDsoNumber($this->application->dso_number);
        $this->application->refresh();

        try {
            // Haal aanvullende details op via de externe API
            $ruleDataResponse = $apiService->fetchApplicationRuleData($this->application->id, $this->detailsFilename);

            // check if the response is empty
            if (empty($ruleDataResponse)) {
                // Log de fout of handel de exception af zoals nodig
                Log::warning("Geen regeldata ontvangen voor application {$this->application->id}");

                return false;
            }

            $resultStatus = $this->resultStatus($ruleDataResponse);

            // Gebruik de 'public' disk
            $disk = Storage::disk('local');
            $folder = 'rule_data';
            $filename = $this->application->id.'.json';
            $path = $folder.'/'.$filename;

            if (
                $resultStatus !== 'complete'
                && $this->existingRuleDataIsComplete($disk, $path)
            ) {
                Log::warning(
                    'Gedeeltelijke regeldata heeft bestaande complete regeldata niet overschreven',
                    ['application_id' => $this->application->id],
                );
                $application = Application::find($this->application->id);
                if ($application) {
                    $recoveryService->markResult($application, 'complete');
                }

                return true;
            }

            // Als het bestand al bestaat, hernoem het met een timestamp
            if ($disk->exists($path)) {
                $timestamp = time();
                $newFilename = $this->application->id.'_'.$timestamp.'.json';
                $newPath = $folder.'/'.$newFilename;
                $disk->move($path, $newPath);
            }

            // Maak het nieuwe bestand aan met de opgehaalde data
            $disk->put(
                $path,
                json_encode($ruleDataResponse, JSON_THROW_ON_ERROR),
            );

            // Update de application met de nieuwe rule_data_path
            $application = Application::findOrFail($this->application->id);
            $application->rule_data_path = $path;

            // Adresgegevens uit de regeldata: address.{street, house_number, postal_code, city}
            $address = $ruleDataResponse['address'] ?? null;

            if ($address) {
                $application->street = $address['street'] ?? null;
                $application->house_number = $address['house_number'] ?? null;
                $application->postal_code = $address['postal_code'] ?? null;
                $application->city = $address['city'] ?? null;
            }
            $application->save();
            $recoveryService->markResult($application, $resultStatus);
            // Pas voorselecteren als alle regels binnen zijn; bij gedeeltelijke data volgt dat na het opnieuw ophalen.
            if ($resultStatus === 'complete') {
                VoorselecteerArtikelen::dispatch($application->id);
            }

            if (
                $this->refreshApplicationFromZaaksysteem
                && config('services.zaaksysteem.enabled')
            ) {
                $result = $zaaksysteem->updateApplicationByDsoNumber($application->dso_number);
                if (! $result) {
                    Log::error("FetchApplicationRuleDataJob: application {$application->id} niet bijgewerkt vanuit het zaaksysteem");
                }
            }

            return true;
        } catch (QuickScanRequestFailed $e) {
            $application = Application::find($this->application->id);
            $shouldReport = $application
                ? $recoveryService->recordFailure($application, $e)
                : true;

            Log::warning(
                "Regeldata tijdelijk of definitief niet beschikbaar voor application {$this->application->id}",
                [
                    'quickscan_status' => $e->statusCode,
                    'quickscan_code' => $e->errorCode,
                    'quickscan_phase' => $e->phase,
                    'retryable' => $e->retryable,
                ],
            );
            if ($shouldReport) {
                report($e);
            }

            return false;
        } catch (\Exception $e) {
            Log::error(
                "Fout bij het ophalen van regeldata voor application {$this->application->id}",
                [
                    'exception' => $e::class,
                    'quickscan_status' => $e instanceof QuickScanRequestFailed
                        ? $e->statusCode
                        : null,
                ],
            );
            throw $e;
        } finally {
            $this->markFetchingDetailsCompleted();
        }
    }

    public function failed(\Throwable $exception): void
    {
        $this->markFetchingDetailsCompleted();
    }

    private function markFetchingDetailsCompleted(): void
    {
        // tinyint(1): Larastan leest de kolom als int; 0 is hetzelfde als false.
        $this->application->is_fetching_details = 0;

        if ($this->application->exists) {
            Application::whereKey($this->application->getKey())
                ->update(['is_fetching_details' => false]);
        }
    }

    private function resultStatus(array $ruleData): string
    {
        if (is_string($ruleData['result_status'] ?? null)) {
            return $ruleData['result_status'];
        }

        return ($ruleData['requires_manual_check'] ?? false)
            || ! empty($ruleData['errors'] ?? [])
            ? 'partial_manual'
            : 'complete';
    }

    private function existingRuleDataIsComplete($disk, string $path): bool
    {
        if (! $disk->exists($path) || $disk->size($path) === 0) {
            return false;
        }

        $existing = json_decode($disk->get($path), true);
        if (! is_array($existing)) {
            return false;
        }

        return $this->resultStatus($existing) === 'complete'
            && ($existing['advice_eligible'] ?? true) !== false;
    }
}
