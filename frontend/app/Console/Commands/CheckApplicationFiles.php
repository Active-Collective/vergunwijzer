<?php

namespace App\Console\Commands;

use App\Jobs\FetchApplicationDetailsJob;
use App\Jobs\FetchApplicationRuleDataJob;
use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ApplicationRuleDataReviewService;
use App\Support\AanvraagBestanden;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class CheckApplicationFiles extends Command
{
    protected $signature = 'applications:check-files {--limit=1 : Maximum number of jobs to dispatch}';

    protected $description = 'Controleer bestanden voor Applications en voer acties uit als ze ontbreken';

    public function handle(ApplicationRuleDataRecoveryService $recoveryService): void
    {
        $this->info('Start met controleren van application-bestanden...');
        $remaining = max(0, (int) $this->option('limit'));

        Application::query()
            ->where('application_category_id', ApplicationCategory::VERGUNNINGSAANVRAAG)
            ->whereNull('rule_data_path')
            ->whereNotNull('dso_number')
            ->where('created_at', '<', Carbon::now()->subMinutes(15))
            ->where(function ($query): void {
                $query->whereNull('rule_data_recovery_status')
                    ->orWhereIn('rule_data_recovery_status', [
                        ApplicationRuleDataRecoveryService::PENDING,
                        ApplicationRuleDataRecoveryService::RETRY_WAIT,
                    ]);
            })
            ->where(function ($query): void {
                $query->whereNull('rule_data_retry_at')
                    ->orWhere('rule_data_retry_at', '<=', now());
            })
            ->chunkById(100, function ($applications) use (&$remaining, $recoveryService) {
                foreach ($applications as $application) {
                    if ($remaining === 0) {
                        return false;
                    }

                    $detailsFile = $this->detailsFile($application);
                    $jsonPath = 'rule_data/'.$application->id.'.json';

                    if (! $this->detailsFileIsUsable($detailsFile)) {
                        if (! $this->reserveAttempt('details', $application)) {
                            continue;
                        }

                        $recoveryService->markPending($application);
                        $this->info("Details bestand ontbreekt voor Application ID {$application->id}, dispatch job...");
                        FetchApplicationDetailsJob::dispatch($application, true)
                            ->onQueue('historical-recovery');
                        $this->info("Details ophalen voor Application ID {$application->id} is ingepland.");
                        $remaining--;
                    } elseif (! Storage::disk('local')->exists($jsonPath)) {
                        if (! $this->reserveAttempt('rule-data', $application)) {
                            continue;
                        }

                        $recoveryService->markPending($application);
                        $this->info("Rule data ontbreekt voor Application ID {$application->id}, dispatch job...");
                        FetchApplicationRuleDataJob::dispatch(
                            $application,
                            $detailsFile,
                            false,
                        )->onQueue('historical-recovery');
                        $this->info("Rule data ophalen voor Application ID {$application->id} is ingepland.");
                        $remaining--;
                    }
                }
            });

        $this->herstelGedeeltelijkeRegeldata($remaining, $recoveryService);

        $this->info('Controle afgerond.');
    }

    /**
     * Dossiers met onvolledige regeldata (bron gaf maar een deel terug) opnieuw proberen, hooguit één keer per
     * dag en alleen voor recente dossiers. De job laat bestaande complete data nooit door gedeeltelijke
     * overschrijven.
     */
    protected function herstelGedeeltelijkeRegeldata(int $remaining, ApplicationRuleDataRecoveryService $recoveryService): void
    {
        if ($remaining === 0) {
            return;
        }

        $reviewService = app(ApplicationRuleDataReviewService::class);

        Application::query()
            ->where('application_category_id', ApplicationCategory::VERGUNNINGSAANVRAAG)
            ->whereNotNull('rule_data_path')
            ->whereNotNull('dso_number')
            ->where('rule_data_recovery_status', ApplicationRuleDataRecoveryService::MANUAL_REVIEW)
            // ponytail: recent dossiers; oudere blijven handmatig via "Haal data opnieuw op"
            ->where('created_at', '>', Carbon::now()->subDays(14))
            ->chunkById(100, function ($applications) use (&$remaining, $reviewService) {
                foreach ($applications as $application) {
                    if ($remaining === 0) {
                        return false;
                    }

                    if (! $reviewService->resolve($application)->hasReason(ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE)
                        || ! $this->detailsFileIsUsable($this->detailsFile($application))
                        || ! Cache::add("applications:check-files:partial:{$application->id}", true, now()->addDay())) {
                        continue;
                    }

                    $this->info("Onvolledige rule data voor Application ID {$application->id}, dispatch job...");
                    FetchApplicationRuleDataJob::dispatch(
                        $application,
                        $this->detailsFile($application),
                        false,
                    )->onQueue('historical-recovery');
                    $remaining--;
                }
            });
    }

    protected function detailsFile(Application $application): string
    {
        return AanvraagBestanden::pad($application->id);
    }

    protected function detailsFileIsUsable(string $path): bool
    {
        $disk = Storage::disk('local');

        return $disk->exists($path) && $disk->size($path) > 0;
    }

    protected function reserveAttempt(string $type, Application $application): bool
    {
        return Cache::add(
            "applications:check-files:{$type}:{$application->id}",
            true,
            now()->addMinutes(20)
        );
    }
}
