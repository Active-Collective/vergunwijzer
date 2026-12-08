<?php

namespace App\Listeners;

use App\Events\ApplicationCreated;
use App\Jobs\FetchApplicationDetailsJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class DispatchFetchDetailsJob implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Handle het event.
     */
    public function handle(ApplicationCreated $event): void
    {
        // Haal de application uit het event object
        $application = $event->application;

        // Dispatch de job om extra details op te halen
        FetchApplicationDetailsJob::dispatch($application);
    }
}
