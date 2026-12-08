<?php

namespace App\Console\Commands;

use App\Contracts\Zaaksysteem;
use App\Models\Application;
use Illuminate\Console\Command;

class UpdateApplications extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'applications:update {--all : Update alle applicaties, niet alleen die van de afgelopen week}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update alle applications die minder dan een week oud zijn via het zaaksysteem';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(Zaaksysteem $service)
    {
        if (! config('services.zaaksysteem.enabled')) {
            $this->info('Updates vanuit het zaaksysteem overgeslagen: de koppeling staat uit.');

            return 0;
        }

        // Check of de --all flag is meegegeven
        if ($this->option('all')) {
            $applications = Application::all();
            $this->info('Alle applicaties worden geüpdatet.');
        } else {
            $applications = Application::where('created_at', '>=', now()->subWeek())->get();
            $this->info('Alleen applicaties van de afgelopen week worden geüpdatet.');
        }

        // Houd bij hoeveel applications succesvol zijn geüpdatet
        $successCount = 0;
        $failCount = 0;

        foreach ($applications as $application) {
            // Roep de functie aan en controleer het resultaat
            $result = $service->updateApplicationByDsoNumber($application->dso_number);

            if ($result) {
                $this->info("Application {$application->dso_number} succesvol geüpdatet.");
                $successCount++;
            } else {
                $this->error("Application {$application->dso_number} NIET geüpdatet.");
                $failCount++;
            }
        }

        $this->info("Update afgerond. Succes: $successCount, Falen: $failCount");

        return 0;
    }
}
