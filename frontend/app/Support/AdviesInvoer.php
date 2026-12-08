<?php

namespace App\Support;

use App\Jobs\ProcessAdvice;
use App\Models\ApplicationAdvice;

/**
 * Leesbare weergave van de input van een advies (voor feedback en geschiedenis): wat de behandelaar invulde en
 * wat er naar de quick-scan is gestuurd. Oudere adviezen hebben geen bewaarde aanvraag; dan alleen de ingevulde velden.
 */
final class AdviesInvoer
{
    private const ACTIVITEITEN = ['dakkapel' => 'Dakkapel', 'dakopbouw' => 'Dakopbouw', 'aan_en_uitbouw' => 'Aan- en uitbouw'];

    /** @return array<string, string> label => waarde (lege waarden ontbreken) */
    public static function samenvatting(ApplicationAdvice $advies): array
    {
        $aanvraag = (array) $advies->quickscan_request;
        // Het model dat de quick-scan werkelijk gebruikte (meta) gaat voor het model uit de aanvraag; oudere adviezen hebben geen meta.
        $meta = (array) $advies->quickscan_meta;
        $maten = array_filter((array) $advies->dakkapel_maten, fn ($v) => $v !== null && $v !== '');
        $hoogtes = array_filter([
            'goothoogte bestaand' => $advies->existing_eave_height,
            'goothoogte nieuw' => $advies->new_eave_height,
            'bouwhoogte bestaand' => $advies->existing_building_height,
            'bouwhoogte nieuw' => $advies->new_building_height,
        ], fn ($v) => $v !== null && $v !== '');

        $rij = [
            'Activiteit' => self::ACTIVITEITEN[$advies->activity] ?? (string) $advies->activity,
            'Soort bouwwerk' => implode(', ', array_filter([
                $advies->is_main_building ? 'hoofdgebouw' : null,
                $advies->is_addition_main_building ? 'toevoeging aan het hoofdgebouw' : null,
            ])),
            'Maten' => collect($hoogtes)->map(fn ($v, $k) => "$k $v m")->implode(', '),
            'Dakkapelmaten' => $maten === [] ? '' : ProcessAdvice::dakkapelMatenTekst($maten),
            'Extra informatie' => trim((string) $advies->extra_information),
            'Getoetste artikelen' => implode('; ', self::artikelen($advies)),
            'Model' => (string) ($meta['model'] ?? $aanvraag['model'] ?? ''),
            'Prompt-versies' => self::promptVersies($meta['prompt_versies'] ?? null),
        ];
        if (isset($aanvraag['_gereconstrueerd'])) {
            $rij['Let op'] = 'Opnieuw opgebouwd ('.($aanvraag['_gereconstrueerd']['op'] ?? '').') met de huidige code en regeldata; niet de aanvraag zoals destijds verstuurd. Het model van toen is onbekend (hier de standaard).';
        }
        if ($aanvraag !== []) {
            $rij['Meegestuurd'] = implode(', ', array_filter([
                'aanvraagtekst van '.number_format(mb_strlen((string) ($aanvraag['application_details'] ?? '')), 0, ',', '.').' tekens',
                ! empty($aanvraag['plan_artikelen']) ? 'begrippen en wijze van meten' : null,
                ! empty($aanvraag['vergunningvrij']) ? 'vergunningvrij bouwen' : null,
            ]));
        }

        return array_filter($rij, fn ($v) => $v !== '');
    }

    /** @param  mixed  $versies  {config-sleutel: versie-id} uit de meta van de quick-scan */
    private static function promptVersies(mixed $versies): string
    {
        if (! is_array($versies)) {
            return '';
        }

        return collect($versies)->map(fn ($id, $sleutel) => "{$sleutel} v{$id}")->implode(', ');
    }

    /** Titels van de artikelen die naar de toets gingen (uit de bewaarde aanvraag, anders uit de keuze). */
    public static function artikelen(ApplicationAdvice $advies): array
    {
        $regels = json_decode((string) (((array) $advies->quickscan_request)['relevant_rules'] ?? ''), true);
        if (is_array($regels) && $regels !== []) {
            return array_keys($regels);
        }
        $gekozen = (array) ($advies->selectedRulesArray()['artikelen'] ?? []);

        return array_values(array_map(fn ($k) => trim(explode('|', (string) $k, 2)[1] ?? (string) $k), $gekozen));
    }

    /** De bewaarde aanvraag als leesbare JSON ("relevant_rules" is een JSON-string in een JSON-string: uitgepakt). */
    public static function volledigeAanvraag(ApplicationAdvice $advies): ?string
    {
        $aanvraag = (array) $advies->quickscan_request;
        if ($aanvraag === []) {
            return null;
        }
        if (is_string($aanvraag['relevant_rules'] ?? null) && is_array($uitgepakt = json_decode($aanvraag['relevant_rules'], true))) {
            $aanvraag['relevant_rules'] = $uitgepakt;
        }

        return json_encode($aanvraag, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
