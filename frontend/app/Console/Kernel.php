<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        if (config('services.quickscan.schedule_application_file_checks')) {
            $schedule->command('applications:check-files --limit='.max(1, (int) config('services.quickscan.file_check_limit')))
                ->everyFifteenMinutes()
                ->withoutOverlapping(30);
        }

        if (config('services.zaaksysteem.enabled')) {
            $schedule->command('app:synchronize-zaaksysteem')->everyFifteenMinutes();
            $schedule->command('applications:update --all')->daily();
        }
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
