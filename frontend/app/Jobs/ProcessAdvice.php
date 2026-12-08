<?php

namespace App\Jobs;

use App\Enums\Bouwactiviteit;
use App\Models\ApplicationAdvice;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\ExternalApiService;
use App\Services\QuickScanConfigClient;
use App\Support\ArtikelSelectie;
use App\Support\VergunningVrij;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProcessAdvice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private $record;

    private $form;

    public $timeout = 3600; // 1 hour

    public $tries = 1; // geen automatische retry voor LLM-calls

    /**
     * Create a new job instance.
     */
    public function __construct($record, $form = null)
    {
        $this->form = $form;
        $this->record = $record;
    }

    /**
     * Execute the job.
     */
    public function handle(
        ExternalApiService $apiService,
        ApplicationRuleDataReviewService $reviewService,
    ): void {
        if ($this->isCancelled()) {
            Log::notice('ProcessAdvice job overgeslagen door stopverzoek voor application '.$this->record->id);
            $this->record->update(['is_generating_advice' => false]);

            return;
        }

        $reviewStatus = $reviewService->resolve($this->record);
        if ($reviewStatus->requiresManualCheck) {
            Log::warning(
                'ProcessAdvice job geblokkeerd omdat de regeldata handmatige controle vereist',
                [
                    'application_id' => $this->record->id,
                    'reasons' => $reviewStatus->reasons,
                ],
            );
            $this->record->update([
                'is_generating_advice' => false,
                'advice_generation_failed' => false,
            ]);

            return;
        }

        $this->record->update(['is_generating_advice' => true, 'advice_generation_failed' => false]);

        try {
            $form = $this->form;
            $invoer = $this->bouwInvoer();
            $sizing = $invoer['sizing'];
            $this->record->update(['relevant_rules' => json_encode($invoer['relevantRules'])]);

            $advice = $apiService->generateAdvice(
                $this->record,
                $invoer['additionalData'],
                $invoer['model'],
                $invoer['extraInformation'],
                $form['activity'],
                $invoer['constructionDesignation'],
                $invoer['isAdditionMainBuilding'],
                $this->cancelCacheKey(),
                $invoer['isMainBuilding'],
                $invoer['dakkapelMaten'] ?: null,
                $invoer['explicitArticles'],
                $invoer['planArtikelen'],
                $invoer['vergunningvrij'],
            ) ?: null;

            if ($this->isCancelled()) {
                Log::notice('ProcessAdvice resultaat genegeerd door stopverzoek voor application '.$this->record->id);

                return;
            }

            if (! $advice) {
                Log::error('No advice generated for application '.$this->record->id);
                $this->record->update(['is_generating_advice' => false, 'advice_generation_failed' => true]);

                return;
            }

            $latestAdvice = $this->record->lastAdvice;

            $payload = [
                'application_id' => $this->record->id,
                'selected_rules' => $form['rules'] ?? [],
                'sizing' => $sizing,
                'activity' => $form['activity'] ?? null,
                'existing_eave_height' => $form['existing_eave_height'] ?? null,
                'new_eave_height' => $form['new_eave_height'] ?? null,
                'existing_building_height' => $form['existing_building_height'] ?? null,
                'new_building_height' => $form['new_building_height'] ?? null,
                'is_main_building' => $form['is_main_building'] ?? false,
                'is_addition_main_building' => $form['is_addition_main_building'] ?? false,
                'extra_information' => $form['extra_information'] ?? null,
                'dakkapel_maten' => $form['dakkapel_maten'] ?? null,
                'quickscan_request' => $apiService->laatsteAdviesAanvraag(),
                'quickscan_meta' => $apiService->laatsteAdviesMeta(),
            ];

            if (! $latestAdvice || $latestAdvice->advice_output !== null) {
                $record = new ApplicationAdvice($payload);
                $record->save();
                $latestAdvice = $record;
            } else {
                $latestAdvice->update($payload);
            }

            $latestAdvice->update(['advice_output' => $advice]);

            Log::notice('Advice generated successfully for application '.$this->record->id);
        } catch (\Exception $e) {
            Log::error('Error generating advice for application '.$this->record->id.': '.$e->getMessage());
            throw $e;
        } finally {
            $this->record->update(['is_generating_advice' => false]);
        }
    }

    /**
     * Bouwt de invoer voor de quick-scan uit het formulier en de regeldata, zonder iets op te slaan of aan te roepen.
     * Ook gebruikt om de aanvraag van oudere adviezen opnieuw op te bouwen (advice:reconstruct-requests).
     *
     * @return array<string, mixed>
     */
    public function bouwInvoer(): array
    {
        $form = $this->form;
        $model = $form['model'] ?? app(QuickScanConfigClient::class)->standaardModel();

        $sizing = sprintf(
            'Bestaand_goothoogte:%s,nieuwe_goothoogte:%s,bestaande_gebouwhoogte:%s,nieuwe_gebouwhoogte:%s',
            $form['existing_eave_height'] ?? '',
            $form['new_eave_height'] ?? '',
            $form['existing_building_height'] ?? '',
            $form['new_building_height'] ?? ''
        );

        $rule_file = Storage::disk('local')->get('rule_data/'.$this->record->id.'.json');
        $regelteksten = json_decode($rule_file, true);
        $constructionDesignation = $regelteksten['bouwaanduidingen']['bouwaanduiding_types'] ?? [];

        $extraInfoParts = [];
        $isAdditionMainBuilding = (bool) ($form['is_addition_main_building'] ?? false);
        $extraInfoParts[] = 'Belangrijk: checkbox "Toevoeging aan hoofdgebouw" staat op '.($isAdditionMainBuilding ? 'ja' : 'nee').'.';

        $isMainBuilding = (bool) ($form['is_main_building'] ?? false);
        if ($isMainBuilding) {
            $extraInfoParts[] = 'Het gaat om een hoofdgebouw: toets een aan- of uitbouw als onderdeel van het hoofdgebouw.';
        }
        if ($isAdditionMainBuilding) {
            $extraInfoParts[] = 'Het is een toevoeging aan het hoofdgebouw';
        }
        if (! empty($form['extra_information'])) {
            $extraInfoParts[] = $form['extra_information'];
        }
        $extraInformation = implode(' ', $extraInfoParts);

        $activityLabel = Bouwactiviteit::tryFrom($form['activity'] ?? '')?->label() ?? ($form['activity'] ?? '');

        $additionalData = $sizing.' | activiteit: '.$activityLabel;

        // Dakkapelmaten: quick-scan rekent de maatvoeringsleden zelf uit; als leesbare
        // tekst gaan ze ook mee voor de leden die het model nog beoordeelt.
        $dakkapelMaten = ($form['activity'] ?? null) === 'dakkapel'
            ? array_filter((array) ($form['dakkapel_maten'] ?? []), fn ($v) => $v !== null && $v !== '')
            : [];
        if ($dakkapelMaten !== []) {
            $additionalData .= ' | dakkapel: '.self::dakkapelMatenTekst($dakkapelMaten);
        }

        // Voeg goothoogte-verschil toe voor dakkapel/dakopbouw (relevant voor artikel 2.3)
        $existingEave = $form['existing_eave_height'] ?? null;
        $newEave = $form['new_eave_height'] ?? null;
        if (is_numeric($existingEave) && is_numeric($newEave)) {
            $goothoogteVerschil = round((float) $newEave - (float) $existingEave, 2);
            $additionalData .= ' | goothoogte_verschil: '.$goothoogteVerschil.' meter';
        }

        // Bouw relevant_rules live op uit JSON-bestand (inclusief gemeente regelteksten zoals artikel 2.3 dakkapel)
        // Een keuze uit de checkboxlijst wint; zonder keuze het oude gedrag (alles + Wonen-filter).
        $selectedRules = $this->form['rules'] ?? [];
        $hasBestemmingSelection = ! empty($selectedRules['bestemmingsvlakken']);
        $ruleTextsFiltered = $this->extractRuleTextsFiltered($regelteksten, $selectedRules, ! $hasBestemmingSelection);

        // Aangevinkte artikelen zijn leidend: precies die gaan naar de toets.
        $gekozenArtikelen = array_values((array) ($selectedRules['artikelen'] ?? []));
        $gekozenArtikelen = ArtikelSelectie::metHoofdgebouwBijBredeDakkapel(
            $regelteksten['bestemmings_vlakken_results'] ?? [],
            $gekozenArtikelen,
            $form['activity'] ?? null,
            (array) ($form['dakkapel_maten'] ?? []),
            $extraInformation,
        );
        if ($gekozenArtikelen !== []) {
            $ruleTextsFiltered['bestemmingsvlakken'] = ['selectie' => [
                ArtikelSelectie::teksten($regelteksten['bestemmings_vlakken_results'] ?? [], $gekozenArtikelen),
            ]];
        }
        $formattedRules = $this->formatRuleText($ruleTextsFiltered);

        $planArtikelen = ArtikelSelectie::planArtikelen($regelteksten, (array) ($selectedRules['bestemmingsvlakken'] ?? []));
        $vergunningvrij = [
            'teksten' => VergunningVrij::teksten($regelteksten),
            'activity' => $form['activity'] ?? null,
            'hoofdgebouw' => $isMainBuilding,
            'hoogte' => $form['new_building_height'] ?? null,
        ];

        return [
            'sizing' => $sizing,
            'model' => $model,
            'additionalData' => $additionalData,
            'extraInformation' => $extraInformation,
            'constructionDesignation' => $constructionDesignation,
            'isAdditionMainBuilding' => $isAdditionMainBuilding,
            'isMainBuilding' => $isMainBuilding,
            'dakkapelMaten' => $dakkapelMaten,
            'explicitArticles' => $gekozenArtikelen !== [],
            'planArtikelen' => $planArtikelen,
            'vergunningvrij' => $vergunningvrij,
            'relevantRules' => $formattedRules,
        ];
    }

    public static function dakkapelMatenTekst(array $maten): string
    {
        $labels = [
            'gevel' => 'gevel',
            'breedte' => 'breedte dakkapel',
            'dakvlakbreedte' => 'breedte dakvlak',
            'hoogte' => 'hoogte vanaf voet dakkapel',
            'afstand_dakvoet' => 'afstand onderzijde tot dakvoet',
            'afstand_nok' => 'afstand bovenzijde tot daknok',
            'afstand_zijkanten' => 'afstand zijkanten tot zijkanten dakvlak',
        ];
        $gevels = ['voor' => 'voorgevel of naar openbaar gebied gerichte zijgevel', 'achter' => 'achtergevel of niet naar openbaar gebied gerichte zijgevel'];

        return collect($labels)
            ->filter(fn ($label, $key) => isset($maten[$key]))
            ->map(fn ($label, $key) => $label.' '.($key === 'gevel' ? ($gevels[$maten[$key]] ?? $maten[$key]) : $maten[$key].' m'))
            ->implode(', ');
    }

    public function failed(\Throwable $exception): void
    {
        if ($this->isCancelled()) {
            $this->record->update(['is_generating_advice' => false, 'advice_generation_failed' => false]);
            Log::warning('ProcessAdvice job gestopt door gebruiker voor application '.$this->record->id);

            return;
        }

        $this->record->update(['is_generating_advice' => false, 'advice_generation_failed' => true]);
        Log::error('ProcessAdvice job definitief mislukt voor application '.$this->record->id.': '.$exception->getMessage());
    }

    private function isCancelled(): bool
    {
        return (bool) Cache::get($this->cancelCacheKey());
    }

    private function cancelCacheKey(): string
    {
        return 'advice_generation_cancelled_'.$this->record->id;
    }

    private function formatRuleText($ruleTexts)
    {
        $adviceOutput = [];

        // Bestemmingsvlakken (checkbox-geselecteerde regels)
        $wonenText = $ruleTexts['bestemmingsvlakken'];
        foreach ($wonenText as $ruleText) {
            foreach ($ruleText as $imroArray) {
                foreach ($imroArray as $key => $text) {
                    $adviceOutput[$key] = [
                        'in_strijd' => false,
                        'regels' => $text,
                        'relevant' => true,
                        'toelichting' => '',
                    ];
                }
            }
        }

        // Gemeente regelteksten (begripsbepaling e.d.) als aanvullende context toevoegen
        // aan elke geselecteerde regel, zodat de LLM termen correct interpreteert
        $gemeenteTeksten = $ruleTexts['omgevingsplannen']['regelteksten_gemeente_results'] ?? [];
        $gemeenteContext = '';
        foreach ($gemeenteTeksten as $rawText) {
            if (! empty($rawText) && is_string($rawText)) {
                $gemeenteContext .= "\n\n".$rawText;
            }
        }

        if (! empty($gemeenteContext) && ! empty($adviceOutput)) {
            foreach ($adviceOutput as $key => &$rule) {
                $rule['regels'] .= "\n\n---\nAanvullende begripsbepaling en context:\n".trim($gemeenteContext);
            }
            unset($rule);
        }

        return $adviceOutput;
    }

    // Extract alleen de teksten van wonen
    public function extractRuleTextsFiltered(array $ruleData, array $selectedRules, bool $selectAll = false): array
    {
        $results = [
            'besluitvlakken' => [],
            'bestemmingsvlakken' => [],
            'bouwvlakken' => [],
            'gebiedsaanduidingen' => [],
            'omgevingsplannen' => [],
        ];
        $bestemmingsvlakken = $selectAll
            ? array_column($ruleData['bestemmings_vlakken_results'] ?? [], 'id')
            : (is_array($selectedRules['bestemmingsvlakken'] ?? null)
                ? $selectedRules['bestemmingsvlakken']
                : collect($selectedRules['bestemmingsvlakken'] ?? [])->toArray());

        // Helper om tekstjes op te halen
        $getTeksten = fn ($item) => $item['teksten'] ?? [];

        // Bestemmingsvlakken
        foreach ($ruleData['bestemmings_vlakken_results'] ?? [] as $vlak) {
            if ($selectAll || in_array($vlak['id'], $bestemmingsvlakken)) {
                $results['bestemmingsvlakken'][$vlak['id']] = $getTeksten($vlak);
            }
        }
        if ($selectAll) {
            $results['bestemmingsvlakken'] = $this->checkForWonen($results['bestemmingsvlakken']);
        }

        // Voeg gemeente regelteksten toe (bevat o.a. artikel 2.3 dakkapel en goothoogte)
        $results['omgevingsplannen']['regelteksten_gemeente_results'] = $ruleData['regelteksten_gemeente_results'] ?? [];

        return $results;
    }

    public function checkForWonen(array $ruleTexts)
    {
        $needle = "De voor 'Wonen' aangewezen gronden";

        foreach ($ruleTexts as $imro => $articles) {
            foreach ($articles as $article) {
                foreach ($article as $text) {
                    if (str_contains($text, $needle)) {
                        $filteredArray = [];
                        $articleArray[] = $article;
                        $filteredArray[$imro] = $articleArray;

                        return $filteredArray;
                    }
                }
            }
        }

        // Geen Wonen-specifieke tekst gevonden: geef alle regels terug als fallback

        return $ruleTexts;
    }
}
