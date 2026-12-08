<?php

namespace App\Filament\Resources\ApplicationResource\Pages;

use App\Contracts\Zaaksysteem;
use App\Enums\Bouwactiviteit;
use App\Filament\Actions\FetchDetailsAction;
use App\Filament\Resources\ApplicationResource;
use App\Jobs\ProcessAdvice;
use App\Models\Application;
use App\Models\ApplicationAdvice;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\Documents\DocumentService;
use App\Support\AanvraagBestanden;
use App\Support\AdviesWeergave;
use App\Support\ArtikelSelectie;
use App\Support\ArtikelVoorstel;
use App\Support\RegelData;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/** @property Application $record */
class EditApplication extends EditRecord
{
    protected static string $resource = ApplicationResource::class;

    /** Tracked as a Livewire property so the transition true→false survives between poll requests. */
    public bool $isGeneratingAdvice = false;

    /** Tracked as a Livewire property for fetch-details job. */
    public bool $isFetchingDetails = false;

    // set title based on record
    public function getTitle(): string
    {
        // description witch max lengt of 30 characters
        $description = $this->record->description;
        if (strlen($description) > 35) {
            $description = substr($description, 0, 35).'...';
        }

        $applicationCategory = $this->record->category->name ?? 'Aanvraag';

        return $applicationCategory.': '.$description;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('Genereer indicatieverzoek document')
                ->label('Genereer indicatieverzoek document')
                ->schema([
                    Textarea::make('extra_info')
                        ->label('Extra informatie')
                        ->placeholder('Voer hier aanvullende informatie in...')
                        ->rows(4),
                ])
                ->action(function (array $data) {
                    $documentService = app(DocumentService::class);

                    // Eventueel extra info verwerken
                    $extraInfo = $data['extra_info'] ?? null;

                    $requestBody = $documentService->getRequestBodyForDocument($this->record->id, $extraInfo);
                    $is_advice = (isset($requestBody['advice']) && $requestBody['advice'] !== '');

                    if ($is_advice) {
                        $this->generateIndicationRequestDocument($extraInfo);
                    } else {
                        Notification::make()
                            ->title('Document niet gemaakt')
                            ->body('Dit indicatieverzoek heeft nog geen advies. Genereer eerst een advies en maak daarna het document.')
                            ->danger()
                            ->send();
                    }
                })
                ->modalHeading('Genereer indicatieverzoek')
                ->modalSubmitActionLabel('Genereer')
                ->icon('heroicon-o-document-text')
                ->size('sm')
                ->labeledFrom('md')
                ->hidden(! $this->record->isIndicationRequest()),
            ActionGroup::make([FetchDetailsAction::make('action')]),
        ];
    }

    /** Voegt feedback toe bij het laatste gegenereerde advies; eerdere feedback blijft bewaard. */
    public function saveFeedback(string $body): void
    {
        $body = trim($body);
        $advies = $this->record->lastGeneratedAdvice();
        if ($body === '' || $advies === null || $this->record->isIndicationRequest()) {
            return;
        }

        $advies->feedbacks()->create(['user_id' => auth()->id(), 'body' => $body]);
        Notification::make()
            ->title('Feedback opgeslagen')
            ->body('Bedankt, je feedback is bij dit advies bewaard; eerdere feedback blijft zichtbaar in de adviesgeschiedenis.')
            ->success()
            ->send();
    }

    // before save
    protected function beforeSave(): void
    {
        $form = $this->form->getState();
        // Een indicatieverzoek heeft geen adviesvelden (regels, activiteit, maten); alleen de brief wordt opgeslagen.
        if ($this->record->isIndicationRequest()) {
            return;
        }
        $sizing = sprintf(
            'Bestaand_goothoogte:%s,nieuwe_goothoogte:%s,bestaande_gebouwhoogte:%s,nieuwe_gebouwhoogte:%s',
            $form['existing_eave_height'] ?? '',
            $form['new_eave_height'] ?? '',
            $form['existing_building_height'] ?? '',
            $form['new_building_height'] ?? ''
        );

        self::createOrUpdateAdvice(
            $this->record->id,
            $this->record->lastAdvice,
            [
                'rules' => $form['rules'],
                'sizing' => $sizing,
                'activity' => $form['activity'],
                'existing_eave_height' => $form['existing_eave_height'] ?? null,
                'new_eave_height' => $form['new_eave_height'] ?? null,
                'existing_building_height' => $form['existing_building_height'] ?? null,
                'new_building_height' => $form['new_building_height'] ?? null,
                'is_main_building' => $form['is_main_building'] ?? false,
                'is_addition_main_building' => $form['is_addition_main_building'] ?? false,
                'extra_information' => $form['extra_information'] ?? null,
                'dakkapel_maten' => $form['dakkapel_maten'] ?? null,
            ]
        );
    }

    protected function createOrUpdateAdvice($applicationId, ?ApplicationAdvice $latestAdvice, array $data)
    {
        $payload = [
            'application_id' => $applicationId,
            'selected_rules' => $data['rules'],
            'sizing' => $data['sizing'],
            'activity' => $data['activity'],
            'existing_eave_height' => $data['existing_eave_height'],
            'new_eave_height' => $data['new_eave_height'],
            'existing_building_height' => $data['existing_building_height'],
            'new_building_height' => $data['new_building_height'],
            'is_main_building' => $data['is_main_building'],
            'is_addition_main_building' => $data['is_addition_main_building'],
            'extra_information' => $data['extra_information'],
            'dakkapel_maten' => $data['dakkapel_maten'] ?? null,
        ];

        if (! $latestAdvice) {
            $record = new ApplicationAdvice($payload);
            $record->save();
        } else {
            $latestAdvice->update($payload);
        }
    }

    protected function afterSave(): void
    {
        redirect($this->getResource()::getUrl('edit', ['record' => $this->record])); // redirect naar zichzelf
    }

    /** De oorspronkelijke acties onder het formulier @return array<Action> */
    protected function getFormActions(): array
    {
        return [
            ...parent::getFormActions(),
            Action::make('generateAdvice')
                ->label(fn () => $this->record->is_generating_advice ? 'Advies wordt gegenereerd...' : 'Genereer Advies')
                ->disabled(fn () => $this->record->is_generating_advice)
                ->action('generateAdvice')
                ->extraAttributes(['style' => 'margin-left: auto;'])
                ->hidden(fn (): bool => $this->record->isIndicationRequest()
                    || app(ApplicationRuleDataReviewService::class)
                        ->resolve($this->record)
                        ->requiresManualCheck),
            Action::make('stopAdviceGeneration')
                ->label('Stop adviesgeneratie')
                ->color('danger')
                ->requiresConfirmation()
                ->action('stopAdviceGeneration')
                ->visible(fn () => $this->record->is_generating_advice && ! $this->record->isIndicationRequest()),
            Action::make('feedback')
                ->label('Feedback')
                ->extraAttributes(['style' => 'margin-left: auto;'])
                ->modalHeading('Feedback bij dit advies')
                ->modalDescription('Hieronder staat wat er naar het advies is gegaan, het advies zelf en de eerdere feedback.')
                ->modalWidth('5xl')
                ->modalSubmitActionLabel('Feedback opslaan')
                ->hidden(fn (): bool => $this->record->isIndicationRequest() || $this->record->lastGeneratedAdvice() === null)
                ->schema(fn (): array => [
                    View::make('components.advies-context')->viewData(function (): array {
                        $advies = $this->record->lastGeneratedAdvice()->load('feedbacks.user');

                        return ['advies' => $advies, 'adviesHtml' => AdviesWeergave::tekst($advies->advice_output), 'toonFeedback' => true];
                    }),
                    Textarea::make('feedback')
                        ->label('Nieuwe feedback')
                        ->placeholder('Wat klopt er niet, of wat ontbreekt er? Eerdere feedback blijft bewaard.')
                        ->required()
                        ->rows(4),
                ])
                ->action(fn (array $data) => $this->saveFeedback((string) $data['feedback'])),
        ];
    }

    public function mount(string|int $record): void
    {

        // get record
        $this->record = Application::find($record);

        if (! $this->record->isIndicationRequest() && config('services.zaaksysteem.enabled')) {

            app(Zaaksysteem::class)->updateApplicationByDsoNumber($this->record->dso_number);

            $detailsFilename = Storage::disk('local')->path(AanvraagBestanden::pad($record));

            if (! file_exists($detailsFilename)) {
                Notification::make()
                    ->title('Gegevens van de aanvraag ontbreken')
                    ->body('De details van deze aanvraag zijn nog niet opgehaald. Klik rechtsboven op "Haal data opnieuw op". (Bestand ontbreekt: application_details_'.$record.'.xml)')
                    ->persistent()
                    ->danger()
                    ->send();
            }

            $rule_file = Storage::disk('local')->get('rule_data/'.$record.'.json');

            $regelteksten = json_decode($rule_file, true);
            if (! $regelteksten) {
                Notification::make()
                    ->title('Regelteksten ontbreken')
                    ->body('De regels voor dit adres zijn niet geladen. Klik rechtsboven op "Haal data opnieuw op". (Bestand ontbreekt of is leeg: rule_data/'.$record.'.json)')
                    ->persistent()
                    ->danger()
                    ->send();
            }
        }

        parent::mount($record);

        $this->isGeneratingAdvice = (bool) $this->record->is_generating_advice;
        $this->isFetchingDetails = (bool) $this->record->is_fetching_details;

        if ($this->record->advice_generation_failed) {
            $this->record->update(['advice_generation_failed' => false]);

            $hasOldAdvice = filled($this->record->lastAdvice?->advice_output);

            Notification::make()
                ->title('Advies niet gemaakt')
                ->body($hasOldAdvice
                    ? 'Het nieuwe advies is niet gelukt. Op de pagina staat nog het vorige advies. Klik op "Genereer Advies" om het opnieuw te proberen.'
                    : 'Het advies is niet gelukt. Klik op "Genereer Advies" om het opnieuw te proberen. Lukt het weer niet, meld het dan bij beheer.')
                ->persistent()
                ->danger()
                ->send();
        }
    }

    public function generateIndicationRequestDocument($extraInformation = ''): void
    {

        try {
            $documentService = app(DocumentService::class);
            $filePath = $documentService->generateDocument($this->record->id, $extraInformation);
            if ($filePath !== null) {
                redirect($this->getResource()::getUrl('edit', ['record' => $this->record])); // redirect naar zichzelf
                Notification::make()
                    ->title('Document gemaakt')
                    ->body('Het document is klaar en wordt gedownload.')
                    ->success()
                    ->send();
            } else {
                Notification::make()
                    ->title('Document niet gemaakt')
                    ->body('Er ging iets mis bij het maken van het document. Probeer het opnieuw.')
                    ->danger()
                    ->send();
            }
        } catch (Exception $e) {
            Notification::make()
                ->title('Document niet gemaakt')
                ->body('Er ging iets mis bij het maken van het document. Probeer het opnieuw; lukt het niet, meld het dan met deze melding: '.$e->getMessage())
                ->persistent()
                ->danger()
                ->send();
        }
    }

    /**
     * AI-voorselectie van de artikelen. Normaal al gemaakt bij binnenkomst (VoorselecteerArtikelen);
     * alleen voor bestemmingen zonder voorstel wordt de AI nu gevraagd. Na het laden blijft een
     * opgeslagen selectie staan; na een andere bestemming wordt de AI-keuze aangevinkt.
     */
    public function voorstelArtikelen(bool $selecteren = false): void
    {
        // Pas voorstellen als alle regels binnen zijn.
        if (! ArtikelVoorstel::regelsBinnen($this->record)) {
            return;
        }

        $vlakIds = (array) ($this->data['rules']['bestemmingsvlakken'] ?? []);
        if (ArtikelVoorstel::onvolledig($this->record, $vlakIds)) {
            ArtikelVoorstel::maak($this->record, $vlakIds);
        }

        $voorstel = (array) $this->record->artikel_voorstel;
        $this->data['artikel_voorstel'] = $voorstel;
        if (! $selecteren && filled($this->record->selected_rules->artikelen ?? null)) {
            return;
        }

        $vlakken = array_filter(
            RegelData::artikelVlakken($this->record),
            fn ($vlak) => in_array($vlak['id'] ?? null, $vlakIds, true),
        );
        [$isMain, $isAddition] = Bouwactiviteit::bouwsoortVlaggen($this->data['activity'] ?? null, $this->data['bouwsoort'] ?? null);
        $this->data['rules']['artikelen'] = ArtikelSelectie::keuze(
            $vlakken,
            $vlakIds,
            ArtikelSelectie::sleutelsVoorVoorstel($vlakken, $voorstel),
            $this->data['activity'] ?? null,
            (bool) $isMain,
            (bool) $isAddition,
        );
    }

    public function pollAdviceStatus(): void
    {
        $this->record = $this->record->fresh();

        if ($this->isFetchingDetails && ! $this->record->is_fetching_details) {
            $this->isFetchingDetails = false;
            Notification::make()
                ->title('Gegevens bijgewerkt')
                ->body('De aanvraag en de regels zijn opnieuw opgehaald.')
                ->success()
                ->send();
            redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));

            return;
        }

        if ($this->isGeneratingAdvice && ! $this->record->is_generating_advice) {
            $this->isGeneratingAdvice = false;
            // Mislukt? Dan meldt mount() dat na het herladen.
            if (! $this->record->advice_generation_failed) {
                Notification::make()
                    ->title('Advies klaar')
                    ->body('Het advies staat op de pagina.')
                    ->success()
                    ->send();
            }
            redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));

            return;
        }

        $this->isFetchingDetails = (bool) $this->record->is_fetching_details;
        $this->isGeneratingAdvice = (bool) $this->record->is_generating_advice;
    }

    public function generateAdvice(): void
    {
        $reviewStatus = app(ApplicationRuleDataReviewService::class)
            ->resolve($this->record);

        if ($reviewStatus->requiresManualCheck) {
            $body = $reviewStatus->hasReason(
                ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE
            )
                ? 'De externe gegevens zijn onvolledig. Klik rechtsboven op "Haal data opnieuw op" en genereer daarna opnieuw.'
                : 'Voor deze aanvraag is geen automatisch advies mogelijk. Toets handmatig aan de regels.';

            Notification::make()
                ->title('Advies niet beschikbaar')
                ->body($body)
                ->persistent()
                ->warning()
                ->send();

            return;
        }

        if ($this->record->is_generating_advice) {
            Notification::make()
                ->title('Advies wordt al gemaakt')
                ->body('Wacht tot het klaar is, of stop het eerst met "Stop adviesgeneratie".')
                ->warning()
                ->send();

            return;
        }

        $form = $this->form->getState();

        Cache::forget($this->adviceCancelKey((int) $this->record->id));

        // Zet de vlag direct zodat de loader meteen zichtbaar is
        $this->record->update(['is_generating_advice' => true]);
        $this->isGeneratingAdvice = true;

        ProcessAdvice::dispatch($this->record, $form);

        $this->dispatch('$refresh');

        Notification::make()
            ->title('Advies wordt gemaakt')
            ->body('Dit duurt enkele minuten. Je kunt op de pagina blijven: die ververst vanzelf zodra het advies klaar is.')
            ->info()
            ->send();
    }

    public function stopAdviceGeneration(): void
    {
        Cache::put($this->adviceCancelKey((int) $this->record->id), true, now()->addHours(2));

        $this->record->update(['is_generating_advice' => false]);
        $this->isGeneratingAdvice = false;

        Notification::make()
            ->title('Adviesgeneratie gestopt')
            ->body('Er wordt geen nieuw advies opgeslagen, ook niet als het al bijna klaar was.')
            ->warning()
            ->send();
    }

    private function adviceCancelKey(int $applicationId): string
    {
        return "advice_generation_cancelled_{$applicationId}";
    }
}
