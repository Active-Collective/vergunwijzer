<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AdviceFeedbackResource\Pages\ListAdviceFeedback;
use App\Filament\Resources\AdviceFeedbackResource\Pages\ViewAdviceFeedback;
use App\Models\AdviceFeedback;
use App\Support\AdviesWeergave;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AdviceFeedbackResource extends Resource
{
    protected static ?string $model = AdviceFeedback::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $label = 'Feedback';

    protected static ?string $pluralLabel = 'Feedback';

    protected static ?string $navigationLabel = 'Feedback';

    protected static string|\UnitEnum|null $navigationGroup = 'Beheer';

    protected static ?int $navigationSort = 20;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Feedback')->columnSpanFull()->schema([
                TextEntry::make('created_at')->label('Datum')->dateTime('d-m-Y H:i'),
                TextEntry::make('user.name')->label('Gebruiker')->placeholder('onbekend'),
                TextEntry::make('advice.application.case_number')->label('Zaakcode')->placeholder('-'),
                TextEntry::make('body')->label('Feedback')->columnSpanFull()->formatStateUsing(fn (?string $state): string => nl2br(e((string) $state)))->html(),
            ])->columns(3),
            Section::make('Input, advies en alle feedback bij dit advies')->columnSpanFull()->schema([
                View::make('components.advies-context')->viewData(fn (AdviceFeedback $record): array => [
                    'advies' => $record->advice->load('feedbacks.user'),
                    'adviesHtml' => AdviesWeergave::tekst($record->advice->advice_output),
                    'toonFeedback' => true,
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['advice.application', 'user']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Datum')->dateTime('d-m-Y H:i')->sortable(),
                TextColumn::make('advice.application.case_number')->label('Zaakcode')->searchable()->placeholder('-'),
                TextColumn::make('advice.activity')->label('Activiteit')->badge()->placeholder('-'),
                TextColumn::make('user.name')->label('Gebruiker')->placeholder('onbekend'),
                TextColumn::make('body')->label('Feedback')->limit(100)->wrap()->searchable(),
            ])
            ->filters([
                SelectFilter::make('activiteit')
                    ->label('Activiteit')
                    ->options(['dakkapel' => 'Dakkapel', 'dakopbouw' => 'Dakopbouw', 'aan_en_uitbouw' => 'Aan- en uitbouw'])
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('advice', fn (Builder $q) => $q->where('activity', $data['value']))
                        : $query),
                SelectFilter::make('user_id')->label('Gebruiker')->relationship('user', 'name'),
                Filter::make('datum')
                    ->label('Periode')
                    ->schema([DatePicker::make('van')->label('Van'), DatePicker::make('tot')->label('Tot en met')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['van'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['tot'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()])
            ->recordUrl(fn (AdviceFeedback $record): string => static::getUrl('view', ['record' => $record]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdviceFeedback::route('/'),
            'view' => ViewAdviceFeedback::route('/{record}'),
        ];
    }
}
