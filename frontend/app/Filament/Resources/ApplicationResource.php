<?php

namespace App\Filament\Resources;

use App\Enums\Bouwactiviteit;
use App\Filament\Actions\FetchDetailsAction;
use App\Filament\Resources\ApplicationResource\ApplicationTable;
use App\Filament\Resources\ApplicationResource\FormHelpers;
use App\Filament\Resources\ApplicationResource\Pages\CreateApplication;
use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Filament\Resources\ApplicationResource\Pages\ListApplication;
use App\Forms\Components\ArtikelKeuze;
use App\Forms\Components\QuillEditor;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\QuickScanConfigClient;
use App\Support\AdviesWeergave;
use App\Support\ArtikelSelectie;
use App\Support\DsoAanvraag;
use App\Support\Geometry\DouglasPeucker;
use App\Support\RegelData;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

class ApplicationResource extends Resource
{
    protected static ?string $model = Application::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    public static function getNavigationLabel(): string
    {
        return 'Aanvragen';
    }

    public static function getLabel(): string
    {
        return 'Aanvraag';
    }

    public static function getPluralLabel(): string
    {
        return 'Aanvragen';
    }

    public static array $buildPlanes = [];

    public static array $coordinates = [];

    public static string $coordinatesType = 'Polygon';

    public static bool $isManualCheck = false;

    public static array $manualCheckReasons = [];

    public static bool $isMonument = false;

    /** Het record van het formulier; leeg bij aanmaken (dan is het model een klassenaam). */
    private static function aanvraag(Schema $schema): ?Application
    {
        return $schema->model instanceof Application ? $schema->model : null;
    }

    public static function form(Schema $schema): Schema
    {
        $zoningPlaneResult = [];
        $omgevingsplanOptions = [];
        $bestemmingsvlakOptions = [];
        $artikelVlakken = [];
        $planDocumenten = [];
        $bouwvlakOptions = [];
        $gebiedsaanduidingenOptions = [];
        $dso = null;
        self::$isManualCheck = false;
        self::$manualCheckReasons = [];

        if (self::aanvraag($schema)?->isIndicationRequest() === false) {
            $currentApplication = Application::whereId(self::aanvraag($schema)->id)->first();

            if ($currentApplication) {
                $dso = DsoAanvraag::gegevens($currentApplication);
                $reviewStatus = app(ApplicationRuleDataReviewService::class)
                    ->resolve($currentApplication);
                self::$isManualCheck = $reviewStatus->requiresManualCheck;
                self::$manualCheckReasons = $reviewStatus->reasons;
            }

            if (
                $currentApplication
                && $currentApplication->rule_data_path
                && Storage::disk('local')->exists($currentApplication->rule_data_path)
            ) {
                $ruleData = RegelData::voor($currentApplication);
                self::$coordinatesType = $ruleData['map']['type'] ?? 'Polygon';
                self::$coordinates = $ruleData['map']['coordinates'] ?? [];
                self::$isMonument = $ruleData['monument']['monument_on_address'] ?? false;
                $mergedVlakkenResults = array_merge(
                    $ruleData['bouw_vlakken_results'] ?? [],
                    $ruleData['bestemmings_vlakken_results'] ?? []
                );
                self::$buildPlanes = array_map(function ($plane) {
                    if (isset($plane['geometrie']['coordinates'])) {
                        $plane['geometrie']['coordinates'] = DouglasPeucker::simplify(
                            $plane['geometrie']['coordinates']
                        );
                    }

                    return $plane;
                }, $mergedVlakkenResults);
                $zoningPlaneResult = FormHelpers::getZoningPlaneList($ruleData['besluitvlakken_results'] ?? []);
                $omgevingsplanOptions = FormHelpers::getOmgevingsplanOptions($schema->model);
                $bestemmingsvlakOptions = FormHelpers::convertSimpleVlakkenToCheckboxOptions($ruleData['bestemmings_vlakken_results'] ?? [], 'Bestemmingsvlak');
                $defaultBestemmingsvlakIds = RegelData::defaultBestemmingsvlakIds($ruleData['bestemmings_vlakken_results'] ?? []);
                $artikelVlakken = $ruleData['bestemmings_vlakken_results'] ?? [];
                $planDocumenten = $ruleData['regelteksten_documenten'] ?? [];
                foreach ($bestemmingsvlakOptions as $id => &$option) {
                    $option['selected'] = in_array($id, $defaultBestemmingsvlakIds, true);
                }
                unset($option);
                $bouwvlakOptions = FormHelpers::convertSimpleVlakkenToCheckboxOptions($ruleData['bouw_vlakken_results'] ?? [], 'Bouwvlak');
                $gebiedsaanduidingenOptions = FormHelpers::convertSimpleVlakkenToCheckboxOptions($ruleData['gebieds_aanduidingen_results'] ?? [], 'Gebiedsaanduiding');

            }

        }
        // ↓ kant-en-klare <svg>…</svg>-string
        $externalLinkIcon = svg(
            'heroicon-o-arrow-top-right-on-square',
            ['class' => 'w-4 h-4 shrink-0']   // attribs meteen meegeven
        )->toHtml();

        // Andere bestemming: de AI kiest opnieuw uit de artikelen daarvan (EditApplication::voorstelArtikelen).
        $updateArtikelen = function (Set $set, $livewire) {
            $set('rules.artikelen', []);
            $livewire->js('$wire.voorstelArtikelen(true)');
        };

        /**
         * Maakt een label met optionele tekst-URL-iconen.
         */
        // Zonder eerder advies: velden invullen vanuit de DSO-aanvraag (behandelaar kan aanpassen).
        $voorinvulling = $dso ? DsoAanvraag::voorinvulling($dso) : [];
        $uitDso = fn (string $veld) => ($voorinvulling[$veld] ?? null) !== null ? 'Vooraf ingevuld uit de DSO-aanvraag.' : null;

        $makeLabel = fn (array $item) => new HtmlString(
            e($item['name']).
            collect($item['tekst_urls'] ?? [])
                ->map(fn (string $url) => sprintf(
                    '<a href="%s" target="_blank" rel="noopener noreferrer"
                    class="inline-flex items-center text-primary-600 hover:text-primary-700"
                    style="margin-left: 0.5rem;"
                    title="Bekijk tekst">%s</a>',
                    e($url),
                    $externalLinkIcon
                ))
                ->implode('')
        );

        return $schema
            ->columns([
                'sm' => 1,
                'md' => 12,
                'lg' => 12,
                'xl' => 12,
                '2xl' => 12,
            ])
            ->components([
                View::make('components.advice-generating-loader')
                    ->hiddenOn('create')
                    ->viewData([
                        'isGenerating' => ! is_string($schema->model) && ($schema->model->is_generating_advice ?? false),
                        'isFetching' => ! is_string($schema->model) && ($schema->model->is_fetching_details ?? false),
                    ])
                    ->columnSpan(['sm' => 1, 'md' => 12]),
                Section::make()
                    ->hidden(self::aanvraag($schema)?->isIndicationRequest() === true || (self::aanvraag($schema)?->rule_data_path !== null))
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->columns(['sm' => 1, 'md' => 12])
                    ->schema([
                        View::make('components.handmatige-toets')
                            ->viewData([
                                'variant' => 'danger',
                                'badge' => 'Geen AI-advies mogelijk',
                                'titel' => 'Er mist informatie in de aanvraag',
                                'tekst' => 'Dit kan leiden tot een onjuiste beoordeling. Haal de data opnieuw op met onderstaande knop of met "Haal data opnieuw op" rechtsboven.',
                            ])
                            ->columnSpan(['sm' => 1, 'md' => 12]),
                        Actions::make([
                            FetchDetailsAction::make('form')->after(
                                // reload page
                                fn (Application $record) => redirect(ApplicationResource::getUrl('edit', ['record' => $record]))
                            ),
                        ])
                            ->columnSpan(['sm' => 1, 'md' => 12]),
                    ]),
                Section::make()
                    ->hidden(! in_array(
                        ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE,
                        self::$manualCheckReasons,
                        true,
                    ))
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->columns(['sm' => 1, 'md' => 12])
                    ->schema([
                        View::make('components.handmatige-toets')
                            ->viewData([
                                'variant' => 'warning',
                                'badge' => 'Geen AI-advies mogelijk',
                                'titel' => 'Onvolledige externe gegevens',
                                'view' => 'components.upstream-data-warning',
                                'viewData' => [
                                    'isTerminal' => ($aanvraag = self::aanvraag($schema)) !== null
                                        && app(ApplicationRuleDataRecoveryService::class)->isSourceGone($aanvraag),
                                ],
                            ])
                            ->columnSpan(['sm' => 1, 'md' => 12]),
                        Actions::make([
                            FetchDetailsAction::make('form')->after(
                                fn (Application $record) => redirect(ApplicationResource::getUrl('edit', ['record' => $record]))
                            ),
                        ])
                            ->columnSpan(['sm' => 1, 'md' => 12]),
                    ]),
                Section::make()
                    ->hidden(! in_array(
                        ApplicationRuleDataReviewService::LEGACY_PLAN_NOT_DIGITIZED,
                        self::$manualCheckReasons,
                        true,
                    ))
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->schema([
                        View::make('components.handmatige-toets')
                            ->viewData([
                                'variant' => 'info',
                                'badge' => 'Geen AI-advies mogelijk',
                                'titel' => 'Handmatige toets: plan niet digitaal beschikbaar',
                                'tekst' => 'Dit adres valt onder een plan dat niet digitaal beschikbaar is, dus een AI-advies is hier niet mogelijk. Toets aan de analoge plannen van het gebied; als de gemeente er downloads voor heeft geplaatst, staan die hieronder.',
                                'bestanden' => FormHelpers::analoogPlanBestanden(),
                            ]),
                    ]),

                Section::make('Zaak details')
                    ->hiddenOn('create')
                    ->description(fn (Application $record): string => $record->description ?? '')
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->columns(['sm' => 1, 'md' => 12])
                    ->schema([
                        Placeholder::make('full_address')
                            ->label('Adres')
                            ->content(fn (Application $record): Htmlable => new HtmlString($record->full_address ?? ''))
                            ->disabled()
                            ->columnSpan(['sm' => 1, 'md' => 4]),
                        Placeholder::make('dso_number')
                            ->label('DSO Nummer')
                            ->content(fn (Application $record): string => $record->dso_number ?? '')
                            ->disabled()
                            ->columnSpan(['sm' => 1, 'md' => 4]),
                        Placeholder::make('internal_case_number')
                            ->label('Interne Zaaknummer')
                            ->content(fn (Application $record): string => $record->internal_case_number ?? '')
                            ->disabled()
                            ->columnSpan(['sm' => 1, 'md' => 4]),
                        Placeholder::make('case_number')
                            ->label('Zaaknummer')
                            ->content(fn (Application $record): string => $record->case_number ?? '')
                            ->disabled()
                            ->columnSpan(['sm' => 1, 'md' => 4]),
                        Placeholder::make('status')
                            ->label('Status')
                            ->content(fn (Application $record): string|HtmlString => $record->isWithdrawnByApplicant()
                                ? new HtmlString('<span style="display:inline-block;padding:.1rem .6rem;border-radius:9999px;background:#fee2e2;color:#991b1b;font-size:.8rem;font-weight:600">Ingetrokken door aanvrager</span>'
                                    .'<div style="margin-top:.35rem;font-size:.8rem;opacity:.75">De DSO geeft een door de aanvrager ingetrokken aanvraag meestal niet meer terug, dus regels en advies zijn mogelijk niet beschikbaar.</div>')
                                : ($record->status ?? ''))
                            ->disabled()
                            ->columnSpan(['sm' => 1, 'md' => 4]),
                        Placeholder::make('date')
                            ->label('Ontvangstdatum')
                            // format date
                            ->content(fn (Application $record): string => $record->date ? Carbon::parse($record->date)->format('d-m-Y') : '')
                            ->disabled()
                            ->columnSpan(['sm' => 1, 'md' => 4]),
                    ]),

                Section::make('Aanvraag (DSO)')
                    ->description('Gegevens uit het aanvraagformulier in het Omgevingsloket. Hierop baseert de AI de artikelselectie.')
                    ->hiddenOn('create')
                    ->visible($dso !== null)
                    ->collapsible()
                    ->collapsed()
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->schema([
                        Placeholder::make('dso_aanvraag')
                            ->hiddenLabel()
                            ->content(fn () => FormHelpers::dsoOverzicht($dso ?? [])),
                    ]),

                Grid::make(['sm' => 1, 'md' => 12])
                    ->hidden(self::aanvraag($schema)?->isIndicationRequest() === true)
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->extraAttributes(['class' => 'items-stretch'])
                    ->schema([
                        View::make('components.map')
                            ->hiddenOn('create')
                            // Zonder regeldata geen locatie: dan geen leeg kaartvlak (de waarschuwing bovenaan zegt al wat te doen).
                            ->visible(fn () => ! empty(self::$coordinates))
                            ->reactive()
                            ->viewData([
                                'coordinates' => self::$coordinates,
                                'coordinatesType' => self::$coordinatesType,
                                'buildPlanes' => self::$buildPlanes,
                                'isManualCheck' => self::$isManualCheck,
                                'isMonument' => self::$isMonument,
                            ])
                            ->columnSpan(['sm' => 1, 'md' => 12])
                            ->extraAttributes([
                                'class' => 'flex flex-col h-full',
                            ]),

                        Section::make('Toepasselijke regels')
                            ->hidden(self::$isManualCheck)
                            ->description('Stap 1: vink de bestemming aan waar het bouwwerk op komt. Stap 2: kies welke artikelen daarvan worden getoetst.')
                            ->columnSpan(['sm' => 1, 'md' => 12])
                            ->columns(['sm' => 1, 'md' => 2])
                            ->schema([
                                Grid::make(1)->columnSpan(1)->schema([
                                    CheckboxList::make('rules.bestemmingsvlakken')
                                        ->label('1. Bestemming')
                                        ->helperText('Alleen de aangevinkte bestemmingen worden getoetst.')
                                        ->allowHtml()
                                        ->options(
                                            collect($bestemmingsvlakOptions)
                                                ->mapWithKeys(fn ($item, $key) => [$key => $makeLabel($item)])
                                        )
                                        ->disableOptionWhen(fn (string $value) => ! collect($bestemmingsvlakOptions)->get($value)['selectable'])
                                        ->afterStateHydrated(function (CheckboxList $component) use ($bestemmingsvlakOptions) {
                                            $component->state(
                                                ($component->getRecord() instanceof Application ? $component->getRecord()->selected_rules : null)->bestemmingsvlakken
                                                ?? collect($bestemmingsvlakOptions)->filter(fn ($i) => $i['selected'])->keys()
                                            );
                                        })
                                        ->live()
                                        ->afterStateUpdated($updateArtikelen),

                                    Section::make('Ook op deze locatie')
                                        ->description('Ter informatie, niet getoetst.')
                                        ->collapsible()
                                        ->collapsed()
                                        ->compact()
                                        ->schema([Placeholder::make('overige_regels')
                                            ->hiddenLabel()
                                            ->content(fn () => new HtmlString(collect([
                                                'Bouwvlakken' => $bouwvlakOptions,
                                                'Gebiedsaanduidingen' => $gebiedsaanduidingenOptions,
                                                '(Sub)besluitvlakken' => $zoningPlaneResult,
                                                'Omgevingsplannen' => $omgevingsplanOptions,
                                            ])
                                                ->map(fn ($items) => collect($items)->except('leeg'))
                                                ->filter(fn ($items) => $items->isNotEmpty())
                                                ->map(fn ($items, $soort) => '<p style="margin-top:.5rem"><strong>'.e($soort).'</strong></p><ul style="list-style:disc;padding-left:1.25rem;font-size:.875rem">'.$items->map(fn ($i) => '<li>'.$makeLabel($i)->toHtml().'</li>')->implode('').'</ul>')
                                                ->implode('') ?: 'Geen.'))]),
                                ]),

                                Grid::make(1)->columnSpan(1)->schema([
                                    ArtikelKeuze::make('rules.artikelen')
                                        ->label('2. Getoetste artikelen')
                                        ->helperText('Alleen deze artikelen gaan naar de toets. De AI selecteert ze vooraf op basis van de aanvraag; pas aan waar nodig.')
                                        ->groepen(fn (Get $get) => ArtikelSelectie::groepen(array_filter(
                                            $artikelVlakken,
                                            fn ($vlak) => in_array($vlak['id'] ?? null, (array) $get('rules.bestemmingsvlakken'), true),
                                        ), $planDocumenten))
                                        ->artikelTekst(fn (string $sleutel) => FormHelpers::artikelTekst(ArtikelSelectie::tekst($artikelVlakken, $sleutel)))
                                        ->hintAction(
                                            Action::make('geselecteerdeArtikelen')
                                                ->label('Toelichting')
                                                ->icon('heroicon-o-information-circle')
                                                ->modalHeading('Geselecteerde artikelen')
                                                ->modalSubmitAction(false)
                                                ->modalCancelActionLabel('Sluiten')
                                                ->modalContent(fn (Get $get) => FormHelpers::artikelModal(
                                                    $artikelVlakken,
                                                    (array) $get('rules.artikelen'),
                                                    (array) $get('artikel_voorstel'),
                                                ))
                                        )
                                        ->afterStateHydrated(function (ArtikelKeuze $component, ?Application $record) use ($artikelVlakken, $bestemmingsvlakOptions, $voorinvulling) {
                                            $advice = $record?->lastAdvice;
                                            $vlakIds = (array) ($record?->selected_rules->bestemmingsvlakken
                                                ?? collect($bestemmingsvlakOptions)->filter(fn ($i) => $i['selected'])->keys()->all());
                                            $activiteit = $record->activity ?? ($voorinvulling['activity'] ?? null);
                                            $hoofd = $record?->lastAdvice
                                                ? $record->lastAdvice->is_main_building === 1
                                                : ($voorinvulling['is_main_building'] ?? null);
                                            [$isMain, $isAddition] = Bouwactiviteit::bouwsoortVlaggen($activiteit, $hoofd === null ? null : ($hoofd ? 'hoofdgebouw' : 'bijgebouw'));
                                            $aiKeuze = ArtikelSelectie::keuze(
                                                $artikelVlakken,
                                                $vlakIds,
                                                ArtikelSelectie::sleutelsVoorVoorstel(
                                                    array_filter($artikelVlakken, fn ($vlak) => in_array($vlak['id'] ?? null, $vlakIds, true)),
                                                    (array) $record?->artikel_voorstel,
                                                ),
                                                $activiteit,
                                                (bool) $isMain,
                                                (bool) $isAddition,
                                            );
                                            $component->state(
                                                $record?->selected_rules->artikelen
                                                ?? ($aiKeuze ?: null)
                                                ?? ArtikelSelectie::defaults(
                                                    $artikelVlakken,
                                                    (array) ($record?->selected_rules->bestemmingsvlakken
                                                        ?? collect($bestemmingsvlakOptions)->filter(fn ($i) => $i['selected'])->keys()->all()),
                                                    $advice?->activity,
                                                    (bool) $advice?->is_main_building,
                                                    (bool) $advice?->is_addition_main_building,
                                                )
                                            );
                                        }),

                                    Hidden::make('artikel_voorstel')
                                        ->dehydrated(false)
                                        ->afterStateHydrated(fn (Hidden $component, $record) => $component->state($record?->artikel_voorstel)),
                                    // Start het AI-voorstel na het laden, los van de paginarequest (duurt enkele seconden).
                                    View::make('components.artikel-voorstel-status')->hiddenOn('create'),
                                ]),
                            ]),
                    ]),

                Section::make('Gegevens voor de toets')
                    ->description('Deze gegevens gaan samen met de geselecteerde artikelen naar de AI.')
                    ->hidden(self::$isManualCheck || (self::aanvraag($schema)?->isIndicationRequest() === true))
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->columns(['sm' => 1, 'md' => 2])
                    ->schema([
                        Grid::make(['sm' => 1, 'md' => 2])->columnSpanFull()->schema([
                            Select::make('activity')
                                ->label('Wat wordt er gebouwd?')
                                ->placeholder('Kies de activiteit')
                                ->helperText(fn (?Application $record) => $record?->lastAdvice ? null : $uitDso('activity'))
                                ->afterStateHydrated(function (Select $component, $state) use ($voorinvulling) {
                                    $record = $component->getRecord();
                                    $component->state(($record instanceof Application ? $record->activity : null) ?? $voorinvulling['activity'] ?? '');
                                })
                                ->options(Bouwactiviteit::opties())
                                ->live()
                                // De standaardkeuze volgt de activiteit: een wijziging zet de aangevinkte artikelen opnieuw.
                                ->afterStateUpdated($updateArtikelen),
                            // Alleen bij aan- en uitbouw is dit een keuze; bij dakkapel en dakopbouw volgt het uit de activiteit.
                            Radio::make('bouwsoort')
                                ->label('Wat voor aan- of uitbouw?')
                                ->options([
                                    'bijgebouw' => 'Aanbouw, uitbouw of bijgebouw (bijbehorend bouwwerk: toets aan "Overige bebouwing")',
                                    'hoofdgebouw' => 'Vergroting van het hoofdgebouw zelf (toets aan "Hoofdgebouwen")',
                                ])
                                ->helperText(fn (?Application $record) => $record?->lastAdvice ? null : $uitDso('is_main_building'))
                                ->visible(fn (Get $get) => $get('activity') === 'aan_en_uitbouw')
                                ->dehydrated(false)
                                ->live()
                                // "Hoofdgebouwen" of "Overige bebouwing" volgt deze keuze direct in de artikellijst.
                                ->afterStateUpdated($updateArtikelen)
                                ->afterStateHydrated(function (Radio $component, $record) use ($voorinvulling) {
                                    // Een aanbouw is een bijbehorend bouwwerk: alleen een expliciete keuze maakt er hoofdgebouw van
                                    // (het oude vinkje "toevoeging aan hoofdgebouw" betekende vaak gewoon een aanbouw).
                                    $hoofdgebouw = $record?->lastAdvice
                                        ? $record->lastAdvice->is_main_building === 1
                                        : ($voorinvulling['is_main_building'] ?? null);
                                    $component->state($hoofdgebouw === null ? null : ($hoofdgebouw ? 'hoofdgebouw' : 'bijgebouw'));
                                }),
                        ]),
                        // Opgeslagen velden blijven bestaan voor advies en artikelkeuze; ze worden afgeleid.
                        Hidden::make('is_main_building')
                            ->dehydrateStateUsing(fn (Get $get) => Bouwactiviteit::bouwsoortVlaggen($get('activity'), $get('bouwsoort'))[0]),
                        Hidden::make('is_addition_main_building')
                            ->dehydrateStateUsing(fn (Get $get) => Bouwactiviteit::bouwsoortVlaggen($get('activity'), $get('bouwsoort'))[1]),
                        Grid::make(['sm' => 1, 'md' => 2])->columnSpanFull()->schema([
                            ...collect(['eave' => 'Goothoogte hoofdgebouw (vanaf peil)', 'building' => 'Bouwhoogte hoofdgebouw (vanaf peil)'])->map(fn (string $titel, string $soort) => Fieldset::make($titel)
                                ->columns(2)
                                // Bij een dakkapel tellen de dakkapelmaten, niet de hoogtes van het hoofdgebouw.
                                ->visible(fn (Get $get) => $get('activity') !== 'dakkapel')
                                ->schema([
                                    TextInput::make("existing_{$soort}_height")
                                        ->label('Huidig')
                                        ->numeric()
                                        ->suffix('m')
                                        ->live(onBlur: true)
                                        ->afterStateHydrated(fn (TextInput $component, ?Application $record) => $component->state($record?->lastAdvice?->{"existing_{$soort}_height"})),
                                    TextInput::make("new_{$soort}_height")
                                        ->label('Na verbouwing')
                                        ->numeric()
                                        ->suffix('m')
                                        ->live(onBlur: true)
                                        ->helperText(fn (Get $get) => FormHelpers::hoogteHint($get, $soort) ?? ($soort === 'building' && ! empty($voorinvulling['new_building_height']) ? 'Vooraf ingevuld uit de DSO-aanvraag.' : null))
                                        ->afterStateHydrated(fn (TextInput $component, ?Application $record) => $component->state(
                                            $record->lastAdvice->{"new_{$soort}_height"} ?? ($soort === 'building' ? ($voorinvulling['new_building_height'] ?? null) : null),
                                        )),
                                ]))->values()->all(),
                        ]),
                        Textarea::make('extra_information')
                            ->label('Extra informatie')
                            ->helperText('Bijzonderheden die niet in de aanvraag staan, bijv. "dakkapel aan de achterzijde" of "bestaande uitbouw wordt gesloopt".')
                            ->rows(3)
                            ->columnSpanFull()
                            ->afterStateHydrated(function (Textarea $component, $state, $record) {
                                $component->state($record?->lastAdvice?->extra_information);
                            }),
                    ]),
                Section::make('Maten dakkapel')
                    ->description('Opgegeven maten worden automatisch getoetst aan de dakkapelregels van het plan. Laat leeg wat onbekend is.')
                    ->visible(fn (Get $get) => ! self::$isManualCheck && $get('activity') === 'dakkapel')
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->columns(['sm' => 1, 'md' => 4])
                    ->schema([
                        Select::make('dakkapel_maten.gevel')
                            ->label('Gevel')
                            ->options([
                                'voor' => 'Voorgevel of naar openbaar gebied gerichte zijgevel',
                                'achter' => 'Achtergevel of niet naar openbaar gebied gerichte zijgevel',
                            ])
                            ->helperText(fn (Get $get) => ($voorinvulling['dakkapel_gevel'] ?? null) !== null && $get('dakkapel_maten.gevel') === $voorinvulling['dakkapel_gevel'] ? 'Vooraf ingevuld uit de DSO-aanvraag.' : null)
                            ->afterStateHydrated(fn ($component, $record) => $component->state(
                                $record?->lastAdvice?->dakkapel_maten['gevel'] ?? ($voorinvulling['dakkapel_gevel'] ?? null),
                            )),
                        ...collect([
                            'breedte' => 'Breedte dakkapel',
                            'dakvlakbreedte' => 'Breedte dakvlak',
                            'hoogte' => 'Hoogte vanaf voet dakkapel',
                            'afstand_dakvoet' => 'Afstand onderzijde tot dakvoet',
                            'afstand_nok' => 'Afstand bovenzijde tot daknok',
                            'afstand_zijkanten' => 'Afstand zijkanten tot zijkant dakvlak',
                        ])->map(fn (string $label, string $key) => TextInput::make("dakkapel_maten.{$key}")
                            ->label($label)
                            ->numeric()
                            ->minValue(0)
                            ->suffix('m')
                            ->afterStateHydrated(FormHelpers::hydrateDakkapelMaat($key)))->values()->all(),
                    ]),
                Section::make('Geavanceerd')
                    ->collapsible()
                    ->collapsed()
                    // Modelkeuze is om te vergelijken; behandelaars gebruiken altijd het standaardmodel.
                    ->visible(fn () => auth()->user()?->hasRole('super_admin') ?? false)
                    ->hidden(self::$isManualCheck || (self::aanvraag($schema)?->isIndicationRequest() === true))
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->schema([
                        Select::make('model')
                            ->label('AI-model')
                            ->helperText(fn () => 'Standaard '.app(QuickScanConfigClient::class)->standaardModel().'. Alleen wijzigen om modellen te vergelijken.')
                            ->options(fn () => collect(app(QuickScanConfigClient::class)->modellen())
                                ->mapWithKeys(fn (string $model) => [$model => $model])->all())
                            ->default(fn () => app(QuickScanConfigClient::class)->standaardModel())
                            ->afterStateHydrated(function ($component, $state) {
                                if (blank($state)) {
                                    $component->state(app(QuickScanConfigClient::class)->standaardModel());
                                }
                            }),
                    ]),

                Placeholder::make('advice')
                    ->label('Advies')
                    ->hiddenOn('create')
                    ->content(function (Application $record) {
                        if ($record->is_generating_advice) {
                            return new HtmlString('
                                <style>
                                    @keyframes vw-spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
                                </style>
                                <div style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:1rem;padding:3rem 1rem;text-align:center;">
                                    <svg style="width:2rem;height:2rem;animation:vw-spin 1s linear infinite;color:#2563eb;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle style="opacity:.25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path style="opacity:.75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                                    </svg>
                                    <div>
                                        <p style="margin:0;font-size:1rem;font-weight:600;color:#1e293b;">Advies wordt gegenereerd</p>
                                        <p style="margin:.25rem 0 0;font-size:.875rem;color:#64748b;">Dit kan enkele minuten duren&hellip;</p>
                                    </div>
                                </div>
                            ');
                        }

                        $adviceHtml = (string) AdviesWeergave::tekst($record->advice_output);
                        $feedbacks = $record->lastGeneratedAdvice()?->feedbacks()->with('user')->get() ?? collect();

                        if ($feedbacks->isEmpty()) {
                            return new HtmlString($adviceHtml);
                        }

                        $feedbackHtml = '<div style="margin-top:1.5rem;padding:1rem 1.25rem;background:#f8fafc;border-left:4px solid #94a3b8;border-radius:0 0.375rem 0.375rem 0;">'
                            .'<p style="margin:0 0 .4rem;font-size:.75rem;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;">Gegeven feedback</p>'
                            .$feedbacks->map(fn ($f) => '<p style="margin:0 0 .6rem;white-space:pre-wrap;color:#334155;font-size:.9375rem;line-height:1.6;">'
                                .'<span style="display:block;font-size:.75rem;color:#94a3b8">'.e(($f->user->name ?? 'onbekend').' · '.$f->created_at?->format('d-m-Y H:i')).'</span>'.e($f->body).'</p>')->implode('')
                            .'</div>';

                        return new HtmlString($adviceHtml.$feedbackHtml);
                    })
                    ->extraAttributes(['style' => 'background-color: #fff; padding: 1rem; border-radius: 0.5rem;'])
                    ->reactive()
                    ->visible(fn (Application $record) => ! $record->isIndicationRequest() && ($record->is_generating_advice || filled($record->lastAdvice))
                    )
                    ->columnSpan(['sm' => 1, 'md' => 12]),

                Placeholder::make('advice_overzicht')
                    ->label('Overzicht per onderdeel')
                    ->hiddenOn('create')
                    ->content(function (Application $record) {
                        $regeldata = RegelData::voor($record);
                        $vlakken = $regeldata['bestemmings_vlakken_results'] ?? [];

                        return AdviesWeergave::html(
                            $record->advice_output,
                            $record->lastAdvice?->updated_at?->format('d-m-Y H:i'),
                            // Volledige regeltekst per artikel, uit dezelfde regeldata als de selectie.
                            collect(ArtikelSelectie::overzicht($vlakken))
                                ->mapWithKeys(fn ($a) => [$a['titel'] => FormHelpers::artikelTekst($a['tekst'])])
                                ->all(),
                            ArtikelSelectie::herkomst($vlakken, $regeldata['regelteksten_documenten'] ?? [], (array) ($record->selected_rules->artikelen ?? [])),
                        );
                    })
                    ->extraAttributes(['style' => 'background-color: #fff; padding: 1rem; border-radius: 0.5rem;'])
                    ->visible(fn (Application $record) => ! $record->isIndicationRequest()
                        && ! $record->is_generating_advice
                        && AdviesWeergave::ontleed($record->advice_output) !== null)
                    ->columnSpan(['sm' => 1, 'md' => 12]),

                Placeholder::make('advies_geschiedenis')
                    ->label('Adviesgeschiedenis: input, advies en feedback')
                    ->hiddenOn('create')
                    ->content(function (Application $record) {
                        $totaal = $record->advices()->whereNotNull('advice_output')->count();
                        // De pagina herlaadt tijdens het genereren: alleen de laatste adviezen volledig; de rest staat in het feedbackoverzicht.
                        $adviezen = $record->advices()->whereNotNull('advice_output')->with('feedbacks.user')->latest('id')->limit(10)->get();

                        return new HtmlString(view('components.advies-geschiedenis', ['adviezen' => $adviezen, 'totaal' => $totaal])->render());
                    })
                    ->visible(fn (Application $record) => ! $record->isIndicationRequest()
                        && ! $record->is_generating_advice
                        && $record->advices()->whereNotNull('advice_output')->exists())
                    ->columnSpan(['sm' => 1, 'md' => 12]),

                Tabs::make('')
                    ->hiddenOn('create')
                    ->hidden(self::aanvraag($schema)?->isIndicationRequest() === false || (self::aanvraag($schema)?->latestResultDocument === null))
                    ->columnSpan(['sm' => 1, 'md' => 12])
                    ->tabs([
                        Tab::make('Brief')
                            ->icon('heroicon-o-document')
                            ->columnSpan(12)
                            ->schema([
                                QuillEditor::make('latestResultDocument')
                                    ->hiddenOn('create')
                                    ->label('')
                                    ->fileContents(function (QuillEditor $component) {
                                        return $component->getFileContentFromRecord();
                                    })
                                    ->columnSpan(['sm' => 1, 'md' => 12]),
                            ]),
                        Tab::make('Brief input')
                            ->icon('heroicon-o-document-arrow-down')
                            ->columnSpan(12)
                            ->hiddenOn('create')
                            ->schema([
                                Placeholder::make('applicable_laws')
                                    ->label('Gebruikte informatie')
                                    ->content(function (Application $record) {
                                        $document = $record->latestResultDocument;

                                        if (! $document) {
                                            return '';
                                        }

                                        $json = json_decode($document->input);

                                        return new HtmlString('<pre style="white-space: pre-wrap;">'.e(json_encode($json, JSON_PRETTY_PRINT)).'</pre>');
                                    }),
                            ]),
                        Tab::make('Eerdere versies')
                            ->icon('heroicon-o-document-arrow-down')
                            ->columnSpan(12)
                            ->schema([
                                ...FormHelpers::getOlderDocumentDownloads($schema->model),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return ApplicationTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListApplication::route('/'),
            'create' => CreateApplication::route('/create'),
            'edit' => EditApplication::route('/{record}/edit'),
        ];
    }
}
