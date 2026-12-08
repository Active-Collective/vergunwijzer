<?php

namespace App\Filament\Resources\AdviceFeedbackResource\Pages;

use App\Filament\Resources\AdviceFeedbackResource;
use App\Filament\Resources\ApplicationResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

/** @property \App\Models\AdviceFeedback $record */
class ViewAdviceFeedback extends ViewRecord
{
    protected static string $resource = AdviceFeedbackResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('naarAanvraag')
                ->label('Naar de aanvraag')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn () => ApplicationResource::getUrl('edit', ['record' => $this->record->advice->application_id]))
                ->visible(fn () => $this->record->advice?->application_id !== null),
        ];
    }
}
