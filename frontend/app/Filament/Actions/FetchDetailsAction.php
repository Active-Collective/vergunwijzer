<?php

namespace App\Filament\Actions;

use App\Actions\ApplicationDetailsDispatcher;
use App\Filament\Resources\ApplicationResource;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ApplicationRuleDataReviewService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

class FetchDetailsAction
{
    public static function make(?string $type = 'action'): Action
    {
        return Action::make('fetchDetails')
            ->label('Haal data opnieuw op')
            ->requiresConfirmation()
            ->action(function (Application $record) use ($type) {
                // De lijst verbergt de knop niet (te zwaar: elk regeldata-bestand inlezen); daar vangt dit het af.
                if (app(ApplicationRuleDataReviewService::class)->isManualByDesign($record)) {
                    Notification::make()
                        ->title('Handmatige toets')
                        ->body('Voor deze aanvraag is het plan niet digitaal beschikbaar; regels ophalen is niet mogelijk.')
                        ->warning()
                        ->send();

                    return;
                }

                ApplicationDetailsDispatcher::dispatch($record);

                $url = $type === 'table'
                    ? ApplicationResource::getUrl('index')
                    : ApplicationResource::getUrl('edit', ['record' => $record]);

                redirect($url);
            })
            ->hidden(fn (?Application $record): bool => $record instanceof Application
                && (app(ApplicationRuleDataRecoveryService::class)->isSourceGone($record)
                    // In de lijst (type "table") niet: dat leest per rij het regeldata-bestand (tot tientallen MB).
                    || ($type !== 'table' && app(ApplicationRuleDataReviewService::class)->isManualByDesign($record))))
            ->icon('heroicon-o-cloud-arrow-down');
    }
}
