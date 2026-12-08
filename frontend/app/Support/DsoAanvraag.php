<?php

namespace App\Support;

use App\Models\Application;
use DOMDocument;
use Illuminate\Support\Facades\Storage;

/**
 * Bouwgegevens uit het opgeslagen DSO-verzoek (zie AanvraagBestanden):
 * projectactiviteiten, antwoorden uit de vragenboom en de namen van de bijlagen.
 */
final class DsoAanvraag
{
    /**
     * Alleen vragen over het bouwwerk zelf. Persoonsgegevens (eigenaar, contact) en
     * asbest/bodem/sloop gaan niet naar het model.
     */
    private const RELEVANTE_VRAAG = '/werkzaamheden|waar gaat u bouwen|wat gaat u bouwen|hoogte van het bouwwerk|bouwlagen|bruto (inhoud|vloeroppervlak)|bebouwde oppervlakte|aantal woningen|waarvoor (gebruikt|gaat) u het bouwwerk|gebouwen of om iets anders|plaats van het bouwwerk/i';

    public static function voor(Application $application): string
    {
        $aanvraag = self::gegevens($application);

        return $aanvraag ? self::tekst($aanvraag) : '';
    }

    /** De toelichting van de aanvrager bij het verzoek; leeg als er niets (of "-") is ingevuld. */
    public static function toelichting(Application $application): string
    {
        $tekst = trim((string) (json_decode((string) $application->application_details)->vx_toelichtingVerzoek ?? ''));

        return $tekst === '-' ? '' : $tekst;
    }

    /** Gegevens uit het opgeslagen DSO-verzoek, of null als er geen (bijbehorend) verzoek is. */
    public static function gegevens(Application $application): ?array
    {
        $pad = AanvraagBestanden::pad($application->id);
        if (! $application->dso_number || ! Storage::disk('local')->exists($pad)) {
            return null;
        }
        $aanvraag = self::uitXml(Storage::disk('local')->get($pad));

        // Alleen als het bestand echt bij dit verzoek hoort (een achtergebleven bestand met hetzelfde id niet).
        return $aanvraag['verzoeknummer'] === (string) $application->dso_number ? $aanvraag : null;
    }

    /**
     * Formuliervelden die uit de aanvraag volgen: ['activity' => ?string, 'is_main_building' => ?bool,
     * 'is_addition_main_building' => ?bool]. Null = niet af te leiden; bij twijfel (meerdere soorten
     * werkzaamheden) blijft de activiteit leeg.
     */
    public static function voorinvulling(array $aanvraag): array
    {
        $vraag = fn (string $patroon) => collect($aanvraag['vragen'])->first(fn ($a, $v) => preg_match($patroon, $v)) ?? '';
        $werkzaamheden = $vraag('/^Vink alle werkzaamheden aan/i');
        $omschrijving = $vraag('/^(Beschrijf de werkzaamheden|Wat gaat u bouwen)/i');
        $waar = $vraag('/^Waar gaat u bouwen/i');

        // Aangevinkte werkzaamheden, aangevuld met wat de omschrijving zelf noemt. "Aanbouw, uitbouw of bijgebouw"
        // is ook het dichtstbijzijnde hokje voor een dakopbouw: noemt de omschrijving een dakopbouw en geen
        // uitbouw, dan telt alleen de dakopbouw.
        $bouwKeuze = $werkzaamheden === '' || preg_match('/Aanbouw, uitbouw|Dakkapel plaatsen|Andere (veranderingen|nieuw)/i', $werkzaamheden);
        $dakopbouw = $bouwKeuze && preg_match('/dakopbouw|optopping|(extra|eerste|1e|tweede) verdieping/i', $omschrijving);
        $uitbouwTekst = $bouwKeuze && preg_match('/aanbouw|uitbouw|erker|serre|uitbreid/i', $omschrijving);
        $soorten = array_keys(array_filter([
            'dakopbouw' => $dakopbouw,
            'dakkapel' => str_contains($werkzaamheden, 'Dakkapel plaatsen') || ($bouwKeuze && preg_match('/dakkapel/i', $omschrijving)),
            'aan_en_uitbouw' => $uitbouwTekst || (str_contains($werkzaamheden, 'Aanbouw, uitbouw of bijgebouw') && ! $dakopbouw),
        ]));
        $activity = count($soorten) === 1 ? $soorten[0] : null;
        $opHoofdgebouw = match (true) {
            str_contains($waar, 'hoofdgebouw') => true,
            $waar !== '' => false,
            default => null,
        };

        // "7,5" → 7.5; 7630 en meer is millimeters (7630 → 7.63). Tussen 50 en 1000 is niet te raden (cm of m): leeg.
        $hoogte = str_replace(',', '.', $vraag('/^Wat is de hoogte van het bouwwerk/i'));
        $hoogte = is_numeric($hoogte) && $hoogte >= 1000 ? round($hoogte / 1000, 2) : $hoogte;

        // Gevel van een dakkapel uit de omschrijving: "aan de voorzijde" → voor. Beide of geen: niet raden.
        $plaats = $omschrijving.' '.$vraag('/^Geef hier eventueel een toelichting op de plaats van het bouwwerk/i');
        $voor = preg_match('/\bvoor(zijde|kant|gevel)|\bvoor-\s*(en|of)\s+achter/i', $plaats);
        $achter = preg_match('/\bachter(zijde|kant|gevel)/i', $plaats);

        return [
            'activity' => $activity,
            'new_building_height' => is_numeric($hoogte) && $hoogte > 0 && $hoogte <= 50 ? (float) $hoogte : null,
            'dakkapel_gevel' => $voor !== $achter ? ($voor ? 'voor' : 'achter') : null,
            // Een aanbouw of uitbouw is een bijbehorend bouwwerk, ook als die "aan het hoofdgebouw" komt: artikel "Overige bebouwing".
            'is_main_building' => in_array($activity, ['dakkapel', 'aan_en_uitbouw'], true) ? false : $opHoofdgebouw,
            'is_addition_main_building' => $activity === 'dakkapel' ? true : ($opHoofdgebouw === null ? null : false),
        ];
    }

    /** ['verzoeknummer' => ?string, 'activiteiten' => [...], 'vragen' => [vraag => antwoord], 'bijlagen' => [...]] */
    public static function uitXml(string $xml): array
    {
        $dom = new DOMDocument;
        // Een leeg bestand komt voor (mislukte download); loadXML gooit dan een ValueError.
        if (trim($xml) === '' || ! @$dom->loadXML($xml, LIBXML_NONET)) {
            return ['verzoeknummer' => null, 'activiteiten' => [], 'vragen' => [], 'bijlagen' => []];
        }
        $waarden = fn (string $naam) => array_map(
            fn ($node) => trim(preg_replace('/\s+/', ' ', $node->textContent)),
            iterator_to_array($dom->getElementsByTagNameNS('*', $naam)),
        );

        $vragen = [];
        foreach ($dom->getElementsByTagNameNS('*', 'specificatie') as $specificatie) {
            $vraag = trim($specificatie->getElementsByTagNameNS('*', 'vraagtekst')->item(0)->textContent ?? '');
            $antwoorden = array_filter(array_map(
                fn ($node) => trim(preg_replace('/\s+/', ' ', $node->textContent)),
                iterator_to_array($specificatie->getElementsByTagNameNS('*', 'antwoord')),
            ), fn ($a) => ! in_array(strtolower($a), ['', '-', '0', 'nvt', 'n.v.t.'], true)); // aanvragers vullen vaak 0 in als ze het niet weten
            if ($antwoorden !== [] && preg_match(self::RELEVANTE_VRAAG, $vraag)) {
                // Zelfde vraag bij meerdere activiteiten: één keer.
                $vragen[$vraag] ??= implode('; ', array_map(fn ($a) => ['true' => 'ja', 'false' => 'nee'][$a] ?? $a, $antwoorden));
            }
        }

        return [
            'verzoeknummer' => $waarden('verzoeknummer')[0] ?? null,
            'activiteiten' => array_values(array_unique($waarden('activiteitnaam'))),
            'vragen' => $vragen,
            'bijlagen' => array_values(array_unique($waarden('bestandsnaam'))),
        ];
    }

    public static function tekst(array $aanvraag): string
    {
        $regels = [];
        if ($aanvraag['activiteiten'] !== []) {
            $regels[] = 'Aangevraagde activiteiten: '.implode('; ', $aanvraag['activiteiten']);
        }
        foreach ($aanvraag['vragen'] as $vraag => $antwoord) {
            // ponytail: lange vrije teksten afkappen; de omschrijving staat al apart in de prompt
            $regels[] = '- '.$vraag.' '.mb_strimwidth($antwoord, 0, 400, '…');
        }
        if ($aanvraag['bijlagen'] !== []) {
            $regels[] = 'Bijlagen: '.implode('; ', array_slice($aanvraag['bijlagen'], 0, 20));
        }

        return implode("\n", $regels);
    }
}
