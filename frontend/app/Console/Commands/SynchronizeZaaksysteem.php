<?php

namespace App\Console\Commands;

use App\Contracts\Zaaksysteem;
use Illuminate\Console\Command;

class SynchronizeZaaksysteem extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:synchronize-zaaksysteem';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchroniseert aanvraaggegevens met het zaaksysteem';

    /**
     * Execute the console command.
     */
    public function handle(Zaaksysteem $zaaksysteem)
    {
        if (! config('services.zaaksysteem.enabled')) {
            $this->info('Synchronisatie met het zaaksysteem overgeslagen: de koppeling staat uit.');

            return 0;
        }

        try {
            $zaaksysteem->importIndicationRequests();
            $this->info('Indication requests imported successfully.');
        } catch (\Exception $e) {
            $this->error('Error in importing indication requests: '.$e->getMessage());
        }

        try {
            $zaaksysteem->importPermitApplications();
            $this->info('Permit applications (last 3 months) imported successfully.');
        } catch (\Exception $e) {
            $this->error('Error in importing permit applications: '.$e->getMessage());
        }
    }
}
