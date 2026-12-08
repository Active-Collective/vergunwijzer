<?php

namespace App\Actions;

use App\Jobs\FetchApplicationDetailsJob;
use App\Models\Application;
use Filament\Notifications\Notification;

class ApplicationDetailsDispatcher
{
    public static function dispatch(Application $application): void
    {
        $application->update(['is_fetching_details' => true]);
        $response = FetchApplicationDetailsJob::dispatch($application);

        if ($response) {
            Notification::make()
                ->title('Gegevens worden opgehaald')
                ->body('De aanvraag en de regels worden op de achtergrond bijgewerkt. De pagina ververst vanzelf.')
                ->info()
                ->send();
        } else {
            Notification::make()
                ->title('Ophalen niet gestart')
                ->body('Probeer het opnieuw. Lukt het niet, meld het dan bij beheer.')
                ->warning()
                ->send();
        }
    }
}
