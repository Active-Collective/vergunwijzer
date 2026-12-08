<?php

namespace App\Filament\Resources\ApplicationResource;

use App\Filament\Actions\FetchDetailsAction;
use App\Models\Application;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/** De lijst met aanvragen. */
final class ApplicationTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->paginationPageOptions(['50', '100', '250'])
            ->defaultPaginationPageOption('50')
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('category.name')
                    ->label('Categorie')
                    ->searchable()
                    ->sortable()
                    ->toggleable()
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Indicatieverzoek' => 'primary',
                        'Vergunningsaanvraag' => 'secondary',
                        default => 'gray',
                    }),
                TextColumn::make('status')
                    ->label('Status')
                    ->formatStateUsing(fn (?string $state): ?string => strtolower(trim((string) $state)) === 'ingetrokken (aanvrager)' ? 'Ingetrokken door aanvrager' : $state)
                    ->color(fn (?string $state): ?string => strtolower(trim((string) $state)) === 'ingetrokken (aanvrager)' ? 'danger' : null)
                    ->icon(fn (?string $state): ?string => strtolower(trim((string) $state)) === 'ingetrokken (aanvrager)' ? 'heroicon-m-arrow-uturn-left' : null)
                    ->sortable()
                    ->searchable()
                    ->toggleable()
                    ->badge(),
                TextColumn::make('case_number')
                    ->label('Zaakcode')
                    ->sortable()
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('dso_number')
                    ->label('DSO Nummer')
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                // full address
                TextColumn::make('FullAddress')
                    ->label('Adres')
                    // return as html
                    ->getStateUsing(fn (Application $record): Htmlable => new HtmlString($record->FullAddress))
                    ->searchable(['street', 'house_number', 'postal_code', 'city'])
                    ->toggleable(),
                TextColumn::make('description')
                    ->label('Beschrijving')
                    ->limit(35)
                    ->tooltip(fn ($record) => $record->description)
                    ->sortable()
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('date')
                    ->label('Datum')
                    ->date('d-m-Y')
                    ->sortable()
                    ->searchable()
                    ->toggleable(),
            ])
            ->persistSortInSession()
            ->defaultSort('id', 'desc')
            ->persistFiltersInSession()
            ->filters([
                SelectFilter::make('category.name')
                    ->label('Categorie')
                    ->relationship('category', 'name')
                    ->multiple()
                    ->preload()
                    ->searchable(),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'open' => 'Open',
                        'closed' => 'Gesloten',
                        'pending' => 'In behandeling',
                    ]),
            ])
            ->recordActions([
                EditAction::make()
                    // hidden if rule_data_path is empty
                    ->hidden(fn (Application $record): bool => (empty($record->rule_data_path) && ! $record->isIndicationRequest())),
                // action group
                ActionGroup::make([
                    FetchDetailsAction::make('table'),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
