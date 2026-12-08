<?php

namespace App\Filament\Resources\ApplicationResource;

use App\Models\Application;
use App\Support\ArtikelSelectie;
use App\Support\RegelData;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;

/** Hulpfuncties voor het aanvraagformulier: opties, hints en bestandslijsten. */
final class FormHelpers
{
    public static function dsoOverzicht(array $aanvraag): HtmlString
    {
        $rij = fn (string $label, string $waarde) => '<div style="display:grid;grid-template-columns:minmax(10rem,35%) 1fr;gap:.75rem;padding:.375rem 0;border-bottom:1px solid rgb(0 0 0/.06)">'
            .'<div style="opacity:.7">'.e($label).'</div><div>'.e($waarde).'</div></div>';

        $html = $aanvraag['activiteiten'] ? $rij('Activiteiten', implode('; ', $aanvraag['activiteiten'])) : '';
        foreach ($aanvraag['vragen'] as $vraag => $antwoord) {
            $html .= $rij($vraag, $antwoord);
        }
        if ($aanvraag['bijlagen']) {
            $html .= $rij('Bijlagen', implode('; ', $aanvraag['bijlagen']))
                .'<p style="margin:.5rem 0 0;opacity:.7">De inhoud van de bijlagen (tekeningen, berekeningen) wordt niet gelezen en niet meegenomen in de selectie of het advies; alleen de bestandsnamen. Maten die alleen op tekening staan, moeten handmatig worden getoetst.</p>';
        }

        return new HtmlString('<div style="font-size:.875rem">'.($html ?: 'Geen bouwgegevens in de aanvraag.').'</div>');
    }

    /**
     * De downloads bij een plan dat niet digitaal beschikbaar is (plankaart, toelichting en voorschriften als pdf in
     * public/downloads). Alleen bestanden die er staan: de bronkopie levert ze niet mee, de gemeente plaatst ze zelf.
     *
     * @return list<array{naam: string, url: string, bestand: string, omvang: string}>
     */
    public static function analoogPlanBestanden(): array
    {
        return collect([
            'Plankaart' => 'plankaart.pdf',
            'Toelichting' => 'Toelichting.pdf',
            'Voorschriften (regels)' => 'voorschriften.pdf',
        ])
            ->filter(fn (string $bestand): bool => is_file(public_path("downloads/{$bestand}")))
            ->map(fn (string $bestand, string $naam): array => [
                'naam' => $naam,
                'url' => asset("downloads/{$bestand}"),
                'bestand' => $bestand,
                'omvang' => number_format(filesize(public_path("downloads/{$bestand}")) / 1048576, 1, ',', '').' MB',
            ])
            ->values()
            ->all();
    }

    public static function getOmgevingsplanOptions($record = null): array
    {
        $omgevingsplanOptions = [];
        $currentApplication = Application::whereId($record->id)->first();

        if ($currentApplication && $currentApplication->rule_data_path) {
            $ruleData = RegelData::voor($currentApplication);
            $regelteksten_documenten = $ruleData['regelteksten_documenten'] ?? [];
            // Titel => pagina met de regels; ontbreekt in rule data van vóór de links.
            $links = $ruleData['regelteksten_documenten_links'] ?? [];

            foreach ($regelteksten_documenten as $regeltekst) {
                $omgevingsplanOptions[$regeltekst] = [
                    'name' => $regeltekst,
                    'text' => null,
                    'selectable' => false,
                    'selected' => true,
                    'category' => 'Regeltekst document',
                    'tekst_urls' => isset($links[$regeltekst]) ? [$links[$regeltekst]] : [],
                ];
            }
        }

        return $omgevingsplanOptions;
    }

    /** Modaal: gekozen artikelen met AI-reden en tekst, daaronder de afgevallen artikelen. */
    public static function artikelModal(array $vlakken, array $gekozen, array $voorstel): HtmlString
    {
        $overzicht = ArtikelSelectie::overzicht($vlakken);
        // De reden van de AI hoort bij het voorstel van de AI. Is een artikel anders gekozen dan de AI voorstelde,
        // dan staat dat erbij; anders lijkt de reden van een afgewezen artikel een onderbouwing van de keuze.
        $ai = function (string $sleutel, bool $isGekozen) use ($voorstel) {
            $oordeel = $voorstel[$sleutel] ?? null;
            $voorgesteld = (bool) ($oordeel['voorstel'] ?? false);
            $reden = trim((string) ($oordeel['reden'] ?? ''));
            [$kop, $tekst, $klasse] = match (true) {
                $oordeel === null => ['Handmatig gekozen', 'Geen AI-toelichting beschikbaar.', ' neutraal'],
                $isGekozen && $voorgesteld => ['AI-toelichting', $reden, ''],
                $isGekozen => ['Handmatig gekozen · de AI stelde dit niet voor', 'Reden van de AI: '.$reden, ' neutraal'],
                $voorgesteld => ['De AI stelde dit wel voor · nu uitgezet', $reden, ' neutraal'],
                default => ['AI-toelichting · niet voorgesteld', $reden, ' neutraal'],
            };

            return '<div class="ai'.$klasse.'">'.svg('heroicon-m-sparkles')->toHtml()
                .'<div><span class="ai-label">'.e($kop).'</span>'.e($tekst).'</div></div>';
        };

        $html = '<div wire:ignore><style>'
            .'.artikel{border:1px solid color-mix(in srgb,currentColor 15%,transparent);border-radius:.5rem;padding:.75rem;margin-bottom:.75rem}'
            .'.artikel-titel{font-weight:600;font-size:.9rem}'
            .'.ai{display:flex;gap:.5rem;margin-top:.5rem;padding:.5rem .75rem;border-radius:.375rem;font-size:.85rem;font-style:italic;background:color-mix(in srgb,var(--primary-500) 8%,transparent);border-left:3px solid var(--primary-500)}'
            .'.ai svg{width:1rem;height:1rem;flex-shrink:0;margin-top:.1rem;color:var(--primary-500)}'
            .'.ai.neutraal{background:color-mix(in srgb,currentColor 6%,transparent);border-left-color:color-mix(in srgb,currentColor 35%,transparent)}.ai.neutraal svg,.ai.neutraal .ai-label{color:color-mix(in srgb,currentColor 65%,transparent)}'
            .'.ai-label{display:block;font-style:normal;font-weight:600;font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--primary-600)}'
            .'.artikel details{margin-top:.5rem}.artikel summary{list-style:none;cursor:pointer;font-size:.8rem;font-weight:600;display:flex;gap:.25rem;align-items:center;opacity:.8}'
            .'.artikel summary::-webkit-details-marker{display:none}.artikel summary svg{width:.9rem;height:.9rem;transition:transform .15s}.artikel details[open] summary svg{transform:rotate(90deg)}'
            .'.artikel .tekst{font-size:.85rem;max-height:24rem;overflow:auto;margin-top:.5rem}.artikel .onderdeel{margin-top:.5rem;padding-left:.75rem;border-left:2px solid color-mix(in srgb,currentColor 15%,transparent)}.artikel .onderdeel ol{list-style:decimal;padding-left:1.25rem;margin-top:.25rem}'
            .'.afgevallen{margin-top:1.25rem}.afgevallen>summary{list-style:none;cursor:pointer;font-weight:600;display:flex;gap:.375rem;align-items:center;margin-bottom:.5rem}'
            .'.afgevallen>summary::-webkit-details-marker{display:none}.afgevallen>summary svg{width:1rem;height:1rem;transition:transform .15s}.afgevallen[open]>summary svg{transform:rotate(90deg)}'
            .'</style>';

        $html .= collect($overzicht)->only($gekozen)
            ->map(fn ($a, $sleutel) => '<div class="artikel"><div class="artikel-titel">'.e($a['label']).'</div>'.$ai($sleutel, true)
                .'<details><summary>'.svg('heroicon-m-chevron-right')->toHtml().'Artikeltekst</summary>'.self::artikelTekst($a['tekst']).'</details></div>')
            ->implode('') ?: '<p>Geen artikelen geselecteerd.</p>';

        $afgevallen = collect($overzicht)->except($gekozen)->intersectByKeys($voorstel);
        if ($afgevallen->isNotEmpty()) {
            $html .= '<details class="afgevallen"><summary>'.svg('heroicon-m-chevron-right')->toHtml().'Niet geselecteerd ('.$afgevallen->count().')</summary>'
                .$afgevallen->map(fn ($a, $sleutel) => '<div class="artikel"><div class="artikel-titel">'.e($a['label']).'</div>'.$ai($sleutel, false).'</div>')->implode('')
                .'</details>';
        }

        // wire:ignore: de pagina pollt elke seconde; anders klappen de uitklappers steeds dicht.
        return new HtmlString($html.'</div>');
    }

    /** Verschil plus een waarschuwing bij onlogische hoogtes; blokkeert niets. */
    public static function hoogteHint(Get $get, string $soort): ?HtmlString
    {
        $bestaand = $get("existing_{$soort}_height");
        $nieuw = $get("new_{$soort}_height");
        if (! is_numeric($bestaand) || ! is_numeric($nieuw)) {
            return null;
        }
        $verschil = round((float) $nieuw - (float) $bestaand, 2);
        $tekst = 'Verschil: '.($verschil > 0 ? '+' : '').str_replace('.', ',', (string) $verschil).' m';

        $goot = $get('new_eave_height');
        $bouw = $get('new_building_height');
        $waarschuwing = match (true) {
            $verschil < 0 => 'Na verbouwing lager dan bestaand; klopt dit?',
            $soort === 'building' && is_numeric($goot) && is_numeric($bouw) && (float) $goot > (float) $bouw => 'Goothoogte is hoger dan bouwhoogte; klopt dit?',
            default => null,
        };

        return new HtmlString(e($tekst).($waarschuwing ? '<br><span style="color:#b45309">⚠ '.e($waarschuwing).'</span>' : ''));
    }

    /** Artikeltekst met de letteronderdelen (a., b., ...) en genummerde leden (1., 2., ...) onder elkaar. */
    public static function artikelTekst(string $tekst): string
    {
        $split = ArtikelSelectie::onderdelen($tekst);
        $html = '<div class="tekst max-h-96 overflow-auto text-sm text-gray-700 dark:text-gray-300"><div>'.e($split['intro']).'</div>';
        foreach ($split['delen'] as $letter => $deel) {
            // Zelfde ledensplitsing als DakkapelToets; de RP-tekst herhaalt leden soms, die vallen weg.
            $stukken = preg_split('/(?<![\d,\/])\d{1,2}\.(?=\s*[a-zA-Z])/', $deel);
            $kop = trim(array_shift($stukken));
            $leden = array_values(array_unique(array_filter(array_map(fn ($lid) => rtrim(trim($lid), '; '), $stukken))));
            $html .= '<div class="onderdeel mt-2 border-s-2 border-gray-200 ps-3 dark:border-white/10"><strong>'.$letter.'.</strong> '.e($kop)
                .($leden ? '<ol class="mt-1 list-decimal ps-5">'.implode('', array_map(fn ($lid) => '<li>'.e($lid).'</li>', $leden)).'</ol>' : '')
                .'</div>';
        }

        return $html.'</div>';
    }

    public static function hydrateDakkapelMaat(string $key): \Closure
    {
        return function ($component, $record) use ($key) {
            $component->state($record?->lastAdvice?->dakkapel_maten[$key] ?? null);
        };
    }

    public static function convertSimpleVlakkenToCheckboxOptions(array $vlakList, string $category): array
    {
        $options = [];

        foreach ($vlakList as $vlak) {
            $options[$vlak['id']] = [
                'name' => $vlak['naam'] ?? 'Naam onbekend',
                'text' => $vlak['teksten'] ?? [],
                'selectable' => true,
                'selected' => true,
                'category' => $category,
                'tekst_urls' => $vlak['tekst_urls'] ?? [],
            ];
        }

        return ! empty($options) ? $options : ['leeg' => ['name' => 'Geen regels gevonden', 'selectable' => false, 'selected' => false, 'category' => '']];
    }

    public static function getZoningPlaneList($besluitvlakken_results): array
    {
        $zoningPlaneList = [];
        foreach ($besluitvlakken_results as $besluitvlak) {
            if (! empty($besluitvlak['besluitsubvlakken'])) {
                foreach ($besluitvlak['besluitsubvlakken'] as $besluitsubvlak) {
                    $zoningPlaneList[$besluitsubvlak['id']] = [
                        'name' => $besluitsubvlak['naam'],
                        'text' => $besluitsubvlak['teksten'],
                        'selectable' => true,
                        'selected' => true,
                        'category' => 'Besluitsubvlak',
                        'tekst_urls' => $besluitsubvlak['tekst_urls'] ?? [],
                    ];
                }
            }
            $zoningPlaneList[$besluitvlak['id']] = [
                'name' => $besluitvlak['naam'],
                'text' => $besluitvlak['teksten'],
                'selectable' => true,
                'selected' => true,
                'category' => 'Besluitvak',
                'tekst_urls' => $besluitvlak['tekst_urls'] ?? [],
            ];
        }

        return ! empty($zoningPlaneList) ? $zoningPlaneList : ['leeg' => ['name' => 'Geen regels gevonden', 'selectable' => false, 'selected' => false, 'category' => '']];
    }

    public static function getOlderDocumentDownloads($record): array
    {
        $olderDocuments = [];

        if (is_string($record) || ! $record->isIndicationRequest()) {
            return $olderDocuments;
        }

        $documents = $record->resultDocuments->sortByDesc('created_at');

        if ($documents->isEmpty()) {
            return $olderDocuments;
        }

        foreach ($documents as $document) {
            $olderDocuments[] = Section::make()
                ->heading($document->created_at)
                ->compact()
                ->secondary()
                ->schema([
                    Actions::make([
                        Action::make('Download document')
                            ->label('Download document')
                            ->url(function () use ($document) {
                                return route('document.generateIndicationDocumentByDocumentId', ['id' => $document->id]);
                            }),
                        Action::make('View document'.$document->created_at)
                            ->label('Bekijk gebruikte input')
                            ->modalSubmitAction(false)
                            ->modalCancelActionLabel('Sluiten')
                            ->modalDescription(function () use ($document) {
                                $json = json_decode($document->input);

                                return new HtmlString('<pre class="whitespace-pre-wrap text-xs">'.e(json_encode($json, JSON_PRETTY_PRINT)).'</pre>');
                            }),
                    ]),
                ]);
        }

        return $olderDocuments;
    }
}
