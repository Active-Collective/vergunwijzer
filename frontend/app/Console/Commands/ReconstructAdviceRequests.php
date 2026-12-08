<?php

namespace App\Console\Commands;

use App\Jobs\ProcessAdvice;
use App\Models\Application;
use App\Models\ApplicationAdvice;
use App\Services\ExternalApiService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Bouwt de aanvraag aan de quick-scan opnieuw op voor adviezen van vóór het bewaren ervan (zodat feedback ook daar
 * de input toont). Het is een benadering: de huidige code en regeldata, de ingevulde velden van toen.
 */
class ReconstructAdviceRequests extends Command
{
    protected $signature = 'advice:reconstruct-requests
        {--dry-run : toon wat er zou gebeuren, sla niets op}
        {--all : ook adviezen zonder feedback (standaard alleen adviezen met feedback)}
        {--advice= : alleen dit advies-id}
        {--limit=0 : maximaal dit aantal adviezen}
        {--check : vergelijk de opbouw met de bewaarde aanvraag van recente adviezen (geen opslag)}';

    protected $description = 'Bouwt de quick-scan-aanvraag van oudere adviezen (met feedback) opnieuw op, gemarkeerd als gereconstrueerd';

    public function handle(ExternalApiService $api): int
    {
        if ($this->option('check')) {
            return $this->controleer($api);
        }

        $adviezen = ApplicationAdvice::query()
            ->whereNull('quickscan_request')
            ->whereNotNull('advice_output')
            ->when(! $this->option('all'), fn ($q) => $q->whereHas('feedbacks'))
            ->when($this->option('advice'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->when((int) $this->option('limit') > 0, fn ($q) => $q->limit((int) $this->option('limit')))
            ->get();

        $gelukt = 0;
        $overgeslagen = [];
        foreach ($adviezen as $advies) {
            try {
                $aanvraag = $this->bouw($api, $advies);
            } catch (Throwable $e) {
                $overgeslagen[$advies->id] = mb_substr($e->getMessage(), 0, 100);

                continue;
            }
            if ($aanvraag === null) {
                $overgeslagen[$advies->id] = 'geen regeldata of geen relevante regels';

                continue;
            }
            $aanvraag['_gereconstrueerd'] = [
                'op' => now()->toDateTimeString(),
                'uitleg' => 'Opnieuw opgebouwd met de huidige code en regeldata; niet de aanvraag zoals destijds verstuurd. Het model van toen is onbekend (hier de standaard).',
            ];
            if (! $this->option('dry-run')) {
                $advies->timestamps = false; // updated_at blijft de tijd van het advies
                $advies->forceFill(['quickscan_request' => $aanvraag])->saveQuietly();
            }
            $gelukt++;
        }

        $this->info(($this->option('dry-run') ? '[dry-run] ' : '')."Gereconstrueerd: {$gelukt} van {$adviezen->count()} adviezen.");
        foreach ($overgeslagen as $id => $reden) {
            $this->warn("Advies {$id} overgeslagen: {$reden}");
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed>|null */
    private function bouw(ExternalApiService $api, ApplicationAdvice $advies): ?array
    {
        $aanvraag = Application::find($advies->application_id);
        if ($aanvraag === null || empty($aanvraag->rule_data_path)) {
            return null;
        }

        $selectie = is_string($advies->selected_rules) ? json_decode($advies->selected_rules, true) : $advies->selected_rules;
        $form = [
            'rules' => is_array($selectie) ? $selectie : [],
            'activity' => $advies->activity,
            'existing_eave_height' => $advies->existing_eave_height,
            'new_eave_height' => $advies->new_eave_height,
            'existing_building_height' => $advies->existing_building_height,
            'new_building_height' => $advies->new_building_height,
            'is_main_building' => (bool) $advies->is_main_building,
            'is_addition_main_building' => (bool) $advies->is_addition_main_building,
            'extra_information' => $advies->extra_information,
            'dakkapel_maten' => (array) $advies->dakkapel_maten,
        ];

        $invoer = (new ProcessAdvice($aanvraag, $form))->bouwInvoer();
        $aanvraag->relevant_rules = json_encode($invoer['relevantRules']); // alleen in het geheugen

        $resultaat = $api->bouwAdviesAanvraag(
            $aanvraag,
            $invoer['additionalData'],
            $invoer['model'],
            $invoer['extraInformation'],
            (string) ($form['activity'] ?? ''),
            $invoer['constructionDesignation'],
            $invoer['isAdditionMainBuilding'],
            $invoer['isMainBuilding'],
            $invoer['dakkapelMaten'] ?: null,
            $invoer['explicitArticles'],
            $invoer['planArtikelen'],
            $invoer['vergunningvrij'],
        );

        return $resultaat === false ? null : $resultaat;
    }

    /** Hoe dicht komt de opbouw bij de echt bewaarde aanvraag van recente adviezen? */
    private function controleer(ExternalApiService $api): int
    {
        $adviezen = ApplicationAdvice::query()->whereNotNull('quickscan_request')->orderByDesc('id')->limit(max(1, (int) $this->option('limit') ?: 20))->get();
        $velden = ['relevant_rules', 'application_details', 'original_application_details', 'extra_information', 'construction_designation', 'measurements', 'plan_artikelen', 'vergunningvrij', 'model'];
        $gelijk = array_fill_keys($velden, 0);
        $totaal = 0;
        foreach ($adviezen as $advies) {
            try {
                $nieuw = $this->bouw($api, $advies);
            } catch (Throwable) {
                continue;
            }
            if ($nieuw === null) {
                continue;
            }
            $totaal++;
            $echt = (array) $advies->quickscan_request;
            foreach ($velden as $veld) {
                if (json_encode($echt[$veld] ?? null) === json_encode($nieuw[$veld] ?? null)) {
                    $gelijk[$veld]++;
                } else {
                    $this->line("  advies {$advies->id}: {$veld} verschilt");
                }
            }
        }
        $this->info("Vergeleken: {$totaal} adviezen met een bewaarde aanvraag.");
        foreach ($gelijk as $veld => $n) {
            $this->line(sprintf('  %-30s %d/%d gelijk', $veld, $n, $totaal));
        }

        return self::SUCCESS;
    }
}
