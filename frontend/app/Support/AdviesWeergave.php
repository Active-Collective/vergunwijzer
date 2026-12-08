<?php

namespace App\Support;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Toont het advies uit quick-scan (LlmService.format_advice) als overzicht: eindoordeel,
 * telling en per artikel de onderdelen met hun uitkomst. Een advies in een ander (ouder)
 * formaat geeft null; dan toont de pagina de markdown zoals voorheen.
 */
final class AdviesWeergave
{
    /** Uitkomst per onderdeel; kleuren en iconen (voldoet = success, strijdig = danger, handmatig = warning) staan in de view. */
    private const LABEL = [
        'strijdig' => 'Strijdig',
        'handmatig' => 'Handmatig toetsen',
        'voldoet' => 'Voldoet',
    ];

    /**
     * ['artikelen' => [titel => [['onderdeel', 'uitkomst', 'toelichting', 'berekend']]], 'advies' => string]
     * of null als het advies niet in het verwachte formaat is.
     */
    public static function ontleed(?string $advies): ?array
    {
        // "**4. Vergunningvrij bouwen**" staat na het juridisch advies en telt niet mee in het oordeel.
        $vergunningvrij = [];
        if ($advies && preg_match('/^(.*?)\n\s*\*\*4\. Vergunningvrij bouwen\*\*\s*\n(.*)$/s', $advies, $v)) {
            $advies = $v[1];
            $vergunningvrij = self::ontleedVergunningvrij($v[2]);
        }
        if (! $advies || ! preg_match('/\*\*2\. Beoordeling\*\*\s*\n(.*?)\n\s*\*\*3\. Juridisch advies\*\*\s*\n(.*)$/s', $advies, $m)) {
            return null;
        }

        $artikelen = [];
        foreach (preg_split('/\n/', trim($m[1])) as $regel) {
            if (! preg_match('/^-?\s*(.+?):\s*\*\*(voldoet|strijdig|handmatig)\*\*\.?\s*(.*)$/u', trim($regel), $r)) {
                continue;
            }
            // "4.2.1 Gebouwen en overkappingen c.7" → artikel + onderdeel.
            [$artikel, $onderdeel] = preg_match('/^(.*\S)\s+([a-z](?:\.\d+)?)$/u', $r[1], $d) ? [$d[1], $d[2]] : [$r[1], ''];
            $berekend = (bool) preg_match('/\s*\((berekend|vergeleken)\)\s*$/', $r[3]);
            $artikelen[$artikel][] = [
                'onderdeel' => $onderdeel,
                'uitkomst' => $r[2],
                'toelichting' => trim(preg_replace('/\s*\((berekend|vergeleken)\)\s*$/', '', $r[3])),
                'berekend' => $berekend,
            ];
        }

        return $artikelen === [] && ! str_contains($m[1], 'geen onderdelen')
            ? null
            : ['artikelen' => $artikelen, 'advies' => trim($m[2]), 'vergunningvrij' => $vergunningvrij];
    }

    /** [['naam', 'zin', 'onderdelen' => [...]]] uit de sectie "Vergunningvrij bouwen". */
    private static function ontleedVergunningvrij(string $tekst): array
    {
        /** @var list<array{naam: string, zin: string, onderdelen: list<array<string, mixed>>}> $blokken */
        $blokken = [];
        foreach (preg_split('/\n/', trim($tekst)) as $regel) {
            $regel = trim($regel);
            if (preg_match('/^- (.+?):\s*\*\*(voldoet|strijdig|handmatig)\*\*\.?\s*(.*)$/u', $regel, $r) && $blokken !== []) {
                $blokken[array_key_last($blokken)]['onderdelen'][] = [
                    'onderdeel' => $r[1],
                    'uitkomst' => $r[2],
                    'toelichting' => trim(preg_replace('/\s*\(berekend\)\s*$/', '', $r[3])),
                    'berekend' => (bool) preg_match('/\(berekend\)\s*$/', $r[3]),
                ];
            } elseif (preg_match('/^(.*\)): (.+)$/u', $regel, $k)) {
                $blokken[] = ['naam' => $k[1], 'zin' => $k[2], 'onderdelen' => []];
            }
        }

        return $blokken;
    }

    /**
     * De adviestekst zelf, netter opgemaakt: kopjes per deel en een opsomming bij de beoordeling.
     * Werkt ook voor oudere adviezen (dan alleen markdown met lijststijl).
     */
    public static function tekst(?string $advies): HtmlString
    {
        // "**1. Toepasselijke regelgeving**" op een eigen regel wordt een kopje.
        $markdown = preg_replace('/^\*\*(\d\.\s[^*]+)\*\*\s*$/m', "#### $1\n", (string) $advies);
        // Eerste woord na een kopje met een hoofdletter ("de aanvraag is …" → "De aanvraag is …").
        $markdown = preg_replace_callback('/(^#### .+\n\n)(\p{Ll})/mu', fn ($m) => $m[1].mb_strtoupper($m[2]), $markdown);

        return new HtmlString('<div class="advies-tekst"><style>'
            .'.advies-tekst h4{font-weight:600;font-size:.95rem;margin:1rem 0 .375rem}.advies-tekst h4:first-child{margin-top:0}'
            .'.advies-tekst ul{list-style:disc;padding-left:1.25rem;margin:.25rem 0}.advies-tekst li{margin:.25rem 0}'
            .'.advies-tekst p{margin:.25rem 0;line-height:1.6}'
            .'</style>'.Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]).'</div>');
    }

    /**
     * @param  array<string, string>  $teksten  Opgemaakte volledige artikeltekst (html) per artikeltitel; getoond onder het artikel.
     * @param  array<string, list<array{plan: string, bestemming: string}>>  $herkomst  Plan en bestemming per artikeltitel
     *                                                                                  (ArtikelSelectie::herkomst); de artikelen worden per plan gegroepeerd.
     * @param  'alles'|'oordeel'|'artikelen'  $deel  Welk deel van het overzicht: het oordeel met telling, de artikelen met uitkomsten, of beide.
     */
    public static function html(?string $advies, ?string $gemaaktOp = null, array $teksten = [], array $herkomst = [], string $deel = 'alles'): ?HtmlString
    {
        $advies = self::ontleed($advies);
        if ($advies === null) {
            return null;
        }

        $uitkomsten = collect($advies['artikelen'])->flatten(1)->pluck('uitkomst');
        $eind = $uitkomsten->contains('strijdig') ? 'strijdig' : ($uitkomsten->contains('handmatig') || $uitkomsten->isEmpty() ? 'handmatig' : 'voldoet');

        // Per soort het aantal, bijvoorbeeld "2× voldoet".
        $telling = collect(self::LABEL)
            ->map(fn (string $label, string $soort) => ($n = $uitkomsten->filter(fn ($u) => $u === $soort)->count()) ? ['label' => "{$n}× ".strtolower($label)] : null)
            ->filter()->all();

        // Per plan; een artikel zonder bekende herkomst (ouder advies) komt zonder kop vooraan.
        $perPlan = [];
        foreach ($advies['artikelen'] as $artikel => $onderdelen) {
            foreach ($herkomst[$artikel] ?? [['plan' => '', 'bestemming' => '']] as $h) {
                $perPlan[$h['plan']][$artikel] = [$onderdelen, $h['bestemming']];
            }
        }
        ksort($perPlan, SORT_STRING);

        return new HtmlString(view('components.advies-overzicht', [
            'eind' => $eind,
            'kop' => $uitkomsten->isEmpty() ? 'Niets getoetst' : 'Juridisch advies',
            'oordeel' => self::kortOordeel($advies['advies'], $uitkomsten->filter(fn ($u) => $u === 'handmatig')->count()),
            'telling' => $telling,
            'gemaaktOp' => $gemaaktOp,
            'perPlan' => $perPlan,
            'vergunningvrij' => $advies['vergunningvrij'] ?? [],
            'teksten' => $teksten,
            'labels' => self::LABEL,
            'deel' => $deel,
        ])->render());
    }

    /** De opsomming "handmatig worden getoetst op: …" staat al in de tabel; in de kop alleen het aantal. */
    private static function kortOordeel(string $advies, int $handmatig): string
    {
        $advies = preg_replace(
            '/,? maar moet handmatig worden getoetst op: .*$/s',
            $handmatig ? "; {$handmatig} ".($handmatig === 1 ? 'onderdeel moet' : 'onderdelen moeten').' handmatig worden getoetst.' : '.',
            $advies,
        );

        return ucfirst($advies);
    }
}
