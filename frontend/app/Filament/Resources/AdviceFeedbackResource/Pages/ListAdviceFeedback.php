<?php

namespace App\Filament\Resources\AdviceFeedbackResource\Pages;

use App\Filament\Resources\AdviceFeedbackResource;
use App\Support\FeedbackExport;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListAdviceFeedback extends ListRecords
{
    protected static string $resource = AdviceFeedbackResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exporteer')
                ->label('Exporteren (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => response()->streamDownload(function (): void {
                    $stream = fopen('php://output', 'w');
                    fwrite($stream, "\xEF\xBB\xBF"); // BOM: Excel leest de tekens dan als UTF-8
                    FeedbackExport::schrijf($stream, $this->getFilteredSortedTableQuery()->reorder('id'));
                    fclose($stream);
                }, 'feedback-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8'])),
        ];
    }
}
