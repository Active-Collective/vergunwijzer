<?php

namespace App\Support;

/**
 * Welke artikelen van de aangevinkte bestemmingen naar het model gaan. De behandelaar
 * ziet en wijzigt de selectie. Sleutels zijn "{vlakId}|{artikeltitel}", zodat gelijknamige
 * artikelen van verschillende vlakken uit elkaar blijven.
 */
final class ArtikelSelectie
{
    /** Artikelen zonder grenswaarden of buiten de bouwtoets. */
    private const NIET_TOETSBAAR = '/bestemmingsomschrijving|^\S+\s+algemeen$|^artikel\s+\d+|gebruiksregels|afwijken van de gebruiks|staat van bedrijfsactiviteiten|parkeervoorziening|aan huis verbonden|bed & breakfast/i';

    /** Voorkeursartikelen per activiteit, in volgorde van voorkeur. "geen gebouwen zijnde" telt niet als gebouwen. */
    private const VOORKEUR = [
        // "tekst:" zoekt in de artikeltekst: plannen zonder "Toevoegingen" regelen de dakkapel soms in een ander artikel.
        'dakkapel' => ['/toevoeging/i', 'tekst:dakkapel', '/(?<!geen )gebouwen/i'],
        'dakopbouw' => ['/hoofdgebouwen/i', '/(?<!geen )gebouwen/i'],
        'uitbouw_hoofdgebouw' => ['/hoofdgebouwen/i', '/(?<!geen )gebouwen/i'],
        'uitbouw_toevoeging' => ['/toevoeging/i', '/(?<!geen )gebouwen/i'],
        'uitbouw_bijgebouw' => ['/overige bebouwing|bijbehorend|bijgebouw/i', '/(?<!geen )gebouwen/i'],
    ];

    /** [sleutel => label], per bestemming gegroepeerd en op nummer gesorteerd. */
    public static function options(array $vlakken): array
    {
        return array_map(fn ($a) => $a['label'], self::overzicht($vlakken));
    }

    /**
     * Alle kiesbare artikelen: [sleutel => ['label', 'titel', 'tekst']]. Twee vlakken van dezelfde
     * bestemming geven dezelfde artikelen: die komen één keer voor.
     */
    public static function overzicht(array $vlakken, array $documenten = []): array
    {
        $overzicht = [];
        foreach ($vlakken as $vlak) {
            $naam = preg_replace('/\s*\((enkel|dubbel)bestemming\)$/', '', $vlak['naam'] ?? '');
            $titels = array_values(array_unique(array_column(self::artikelen($vlak), 'titel')));
            foreach (self::artikelen($vlak) as $sleutel => $artikel) {
                $label = trim($naam.' · '.$artikel['titel']);
                if (! in_array($label, array_column($overzicht, 'label'), true)) {
                    $overzicht[$sleutel] = ['label' => $label, 'titel' => $artikel['titel'], 'tekst' => $artikel['tekst'], 'plan' => self::plan($vlak, $documenten), 'bestemming' => $naam, 'volgorde' => [($vlak['type'] ?? '') === 'enkelbestemming' ? 0 : 1, -($vlak['overlap_share'] ?? 0)], 'overig' => self::isOverig($artikel['titel'], $titels)];
                }
            }
        }
        uasort($overzicht, fn ($a, $b) => strnatcasecmp($a['label'], $b['label']));

        return $overzicht;
    }

    /**
     * De kiesbare artikelen per plan en bestemming, voor de artikelkeuze:
     * [['bestemming', 'plan', 'artikelen' => [sleutel => titel], 'overig' => [sleutel => titel]], …].
     * "overig" zijn artikelen die zelden getoetst worden (omschrijving, gebruiksregels, kopartikelen).
     * Enkelbestemmingen staan vooraan, de grootste overlap eerst.
     */
    public static function groepen(array $vlakken, array $documenten): array
    {
        $overzicht = self::overzicht($vlakken, $documenten);
        uasort($overzicht, fn ($a, $b) => strnatcasecmp($a['plan'], $b['plan']) ?: $a['volgorde'] <=> $b['volgorde'] ?: strnatcasecmp($a['bestemming'], $b['bestemming']) ?: strnatcasecmp($a['titel'], $b['titel']));

        $groepen = [];
        foreach ($overzicht as $sleutel => $a) {
            $groep = &$groepen[$a['plan'].'|'.$a['bestemming']];
            $groep ??= ['bestemming' => $a['bestemming'], 'plan' => $a['plan'], 'artikelen' => [], 'overig' => []];
            $groep[$a['overig'] ? 'overig' : 'artikelen'][$sleutel] = $a['titel'];
            unset($groep);
        }

        return array_values($groepen);
    }

    public static function defaults(array $vlakken, array $vlakIds, ?string $activity, bool $isMainBuilding, bool $isAddition): array
    {
        $gekozenVlakken = array_filter($vlakken, fn ($vlak) => in_array($vlak['id'] ?? null, $vlakIds, true));
        $kandidaten = [];
        $kandidaatTeksten = [];
        foreach ($gekozenVlakken as $vlak) {
            $titels = array_values(array_unique(array_column(self::artikelen($vlak), 'titel')));
            foreach (self::artikelen($vlak) as $sleutel => $artikel) {
                if (self::isOverig($artikel['titel'], $titels)) {
                    continue;
                }
                $kandidaten[$sleutel] = $artikel['titel'];
                $kandidaatTeksten[$sleutel] = $artikel['tekst'];
            }
        }
        // Alleen sleutels die als optie getoond worden (dubbele artikelen zijn ontdubbeld).
        $kandidaten = array_intersect_key($kandidaten, self::overzicht($gekozenVlakken));

        $soort = match (true) {
            $activity === 'aan_en_uitbouw' && $isAddition => 'uitbouw_toevoeging',
            $activity === 'aan_en_uitbouw' && $isMainBuilding => 'uitbouw_hoofdgebouw',
            $activity === 'aan_en_uitbouw' => 'uitbouw_bijgebouw',
            default => $activity,
        };

        foreach (self::VOORKEUR[$soort] ?? [] as $patroon) {
            $gekozen = str_starts_with($patroon, 'tekst:')
                ? array_keys(array_filter($kandidaatTeksten, fn ($tekst) => stripos($tekst, substr($patroon, 6)) !== false))
                : array_keys(preg_grep($patroon, $kandidaten));
            if ($gekozen !== []) {
                return $gekozen;
            }
        }

        return array_keys($kandidaten);
    }

    /**
     * De artikelen die standaard worden aangevinkt: bij een bekende activiteit de standaardkeuze, aangevuld met
     * wat de AI kiest uit andere bestemmingen. De AI kiest anders binnen de bouwregels van dezelfde bestemming
     * soms een artikel erbij (bijv. "Hoofdgebouwen" bij een dakkapel); de standaardkeuze volgt de planregels
     * en de feedback van de behandelaars. Zonder activiteit blijft het de keuze van de AI.
     */
    public static function keuze(array $vlakken, array $vlakIds, array $aiSleutels, ?string $activity, bool $isMainBuilding, bool $isAddition): array
    {
        $standaard = self::defaults($vlakken, $vlakIds, $activity, $isMainBuilding, $isAddition);
        if (! $activity || $standaard === [] || $aiSleutels === []) {
            return $aiSleutels ?: $standaard;
        }
        $vlakkenStandaard = array_map(fn ($sleutel) => explode('|', $sleutel, 2)[0], $standaard);
        $aanvulling = array_filter($aiSleutels, fn ($sleutel) => ! in_array(explode('|', $sleutel, 2)[0], $vlakkenStandaard, true));

        return array_values(array_unique([...$standaard, ...$aanvulling]));
    }

    /**
     * Een dakkapel die meer dan de helft van het dakvlak beslaat telt mee voor de goothoogte (wijze van meten, "dakkapel en
     * goothoogte"). Dan hoort ook het artikel over de hoogte van het hoofdgebouw bij de toets.
     */
    public static function metHoofdgebouwBijBredeDakkapel(array $vlakken, array $gekozen, ?string $activity, array $maten, ?string $extra): array
    {
        $breedte = (float) str_replace(',', '.', (string) ($maten['breedte'] ?? 0));
        $dakvlak = (float) str_replace(',', '.', (string) ($maten['dakvlakbreedte'] ?? 0));
        $meerDanHelft = ($dakvlak > 0 && $breedte / $dakvlak > 0.5)
            || preg_match('/dakkapel[^.]*\b(meer dan (de )?helft|meer dan 50\s?%|groter dan 50\s?%)/iu', (string) $extra) === 1;
        if ($activity !== 'dakkapel' || ! $meerDanHelft) {
            return $gekozen;
        }
        $gekozenVlakken = array_unique(array_map(fn ($sleutel) => explode('|', $sleutel, 2)[0], $gekozen));
        foreach ($vlakken as $vlak) {
            if (! in_array($vlak['id'] ?? null, $gekozenVlakken, true)) {
                continue;
            }
            foreach (self::artikelen($vlak) as $sleutel => $artikel) {
                if (preg_match('/hoofdgebouwen/i', $artikel['titel'])) {
                    return array_values(array_unique([...$gekozen, $sleutel]));
                }
            }
        }

        return $gekozen;
    }

    /**
     * Artikelen van de gekozen vlakken voor het AI-voorstel: [['sleutel', 'titel', 'tekst']].
     */
    public static function voorVoorstel(array $vlakken, array $vlakIds): array
    {
        $overzicht = self::overzicht(array_filter($vlakken, fn ($vlak) => in_array($vlak['id'] ?? null, $vlakIds, true)));

        return array_map(
            fn ($sleutel, $a) => ['sleutel' => $sleutel, 'titel' => $a['label'], 'tekst' => $a['tekst']],
            array_keys($overzicht),
            $overzicht,
        );
    }

    /**
     * Sleutels om aan te vinken voor een AI-voorstel, inclusief gelijknamige artikelen van
     * andere vlakken van dezelfde bestemming.
     */
    public static function sleutelsVoorVoorstel(array $vlakken, array $voorstel): array
    {
        $options = self::options($vlakken);
        $labels = array_map(fn ($sleutel) => $options[$sleutel] ?? null, array_keys(array_filter($voorstel, fn ($v) => $v['voorstel'] ?? false)));

        return array_keys(array_filter($options, fn ($label) => in_array($label, $labels, true)));
    }

    /** De volledige tekst van één artikel ("{vlakId}|{titel}"); leeg als het niet bestaat. */
    public static function tekst(array $vlakken, string $sleutel): string
    {
        foreach ($vlakken as $vlak) {
            if (isset(self::artikelen($vlak)[$sleutel])) {
                return self::artikelen($vlak)[$sleutel]['tekst'];
            }
        }

        return '';
    }

    /**
     * Regelteksten voor de gekozen artikelen, als [titel => tekst].
     */
    public static function teksten(array $vlakken, array $gekozen): array
    {
        $teksten = [];
        foreach ($vlakken as $vlak) {
            foreach (self::artikelen($vlak) as $sleutel => $artikel) {
                if (in_array($sleutel, $gekozen, true)) {
                    $teksten[$artikel['titel']] = $artikel['tekst'];
                }
            }
        }

        return $teksten;
    }

    /**
     * Splitst "inleiding a.… b.… c.…" in letteronderdelen, voor de toelichting. Alleen een oplopende reeks vanaf a.
     * telt, zodat een verwijzing als "het bepaalde onder d." geen nieuw onderdeel start.
     */
    public static function onderdelen(string $tekst): array
    {
        preg_match_all('/(?:^|(?<=[\s;:]))([a-z])\.(?=\s*\S)/', $tekst, $matches, PREG_OFFSET_CAPTURE);
        $posities = [];
        $volgende = 'a';
        foreach ($matches[1] as [$letter, $positie]) {
            if ($letter === $volgende) {
                $posities[$letter] = $positie;
                $volgende = chr(ord($letter) + 1);
            }
        }
        if (count($posities) < 2) {
            return ['intro' => $tekst, 'delen' => []];
        }

        $letters = array_keys($posities);
        $delen = [];
        foreach ($letters as $i => $letter) {
            $begin = $posities[$letter] + 2;
            $eind = isset($letters[$i + 1]) ? $posities[$letters[$i + 1]] : strlen($tekst);
            $delen[$letter] = trim(substr($tekst, $begin, $eind - $begin));
        }

        return ['intro' => trim(substr($tekst, 0, $posities['a'])), 'delen' => $delen];
    }

    /** Plancode van een vlak ("NL.IMRO.9999.BPVoorbeeld-VG01") uit de tekst-url; null als die ontbreekt. */
    public static function planId(array $vlak): ?string
    {
        return preg_match('~/documents/([^/]+)/~', $vlak['tekst_urls'][0] ?? '', $m) ? $m[1] : null;
    }

    /**
     * Begrippen en wijze van meten (artikel 1 en 2) van de plannen waartoe de gekozen vlakken behoren:
     * {planId => {naam, begrippen, wijze_van_meten}}. Zonder gekozen vlakken alle plannen.
     */
    public static function planArtikelen(array $regeldata, array $vlakIds): array
    {
        $plannen = (array) ($regeldata['plan_artikelen'] ?? []);
        if ($plannen === []) {
            return [];
        }
        $gekozen = array_filter(
            (array) ($regeldata['bestemmings_vlakken_results'] ?? []),
            fn ($vlak) => $vlakIds === [] || in_array($vlak['id'] ?? null, $vlakIds, true),
        );
        $ids = array_filter(array_map(fn ($vlak) => self::planId($vlak), $gekozen));

        return array_intersect_key($plannen, array_flip($ids));
    }

    /**
     * Plannaam van een vlak: de naam uit de documentenlijst ("Woongebied Oost") of anders uit de
     * plancode in de tekst-url (BPWoongebiedOost → "Woongebied Oost").
     */
    public static function plan(array $vlak, array $documenten = []): string
    {
        if (! preg_match('~/documents/NL\.IMRO\.\d+\.(?:BP|PP)?([^/]+?)(?:-VG\d+)?/~', $vlak['tekst_urls'][0] ?? '', $m)) {
            return 'Overig';
        }
        $kort = fn (string $s) => strtolower(preg_replace('/[^a-z0-9]/i', '', $s));
        foreach ($documenten as $document) {
            if (strlen($kort($document)) > 3 && (str_contains($kort($document), $kort($m[1])) || str_contains($kort($m[1]), $kort($document)))) {
                return $document;
            }
        }

        return ucfirst(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $m[1]));
    }

    /**
     * Waar de gekozen artikelen vandaan komen: [titel => [['plan', 'bestemming'], …]]. Een titel
     * kan in meer plannen voorkomen.
     */
    public static function herkomst(array $vlakken, array $documenten, array $gekozen): array
    {
        $herkomst = [];
        foreach ($vlakken as $vlak) {
            $bestemming = preg_replace('/\s*\((enkel|dubbel)bestemming\)$/', '', $vlak['naam'] ?? '');
            foreach (self::artikelen($vlak) as $sleutel => $artikel) {
                if (in_array($sleutel, $gekozen, true)) {
                    $herkomst[$artikel['titel']][] = ['plan' => self::plan($vlak, $documenten), 'bestemming' => $bestemming];
                }
            }
        }

        return $herkomst;
    }

    /** [sleutel => ['titel', 'tekst']] van één vlak. */
    private static function artikelen(array $vlak): array
    {
        $artikelen = [];
        foreach ($vlak['teksten'] ?? [] as $groep) {
            foreach ((array) $groep as $titel => $tekst) {
                $artikelen[self::key($vlak, (string) $titel)] ??= [
                    'titel' => (string) $titel,
                    'tekst' => is_string($tekst) ? $tekst : json_encode($tekst, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        return $artikelen;
    }

    private static function isOverig(string $titel, array $titels): bool
    {
        return preg_match(self::NIET_TOETSBAAR, trim($titel)) || self::heeftSubartikelen($titel, $titels);
    }

    /** "4.2 Bouwregels" naast "4.2.1 …": de onderliggende artikelen zijn specifieker. */
    private static function heeftSubartikelen(string $titel, array $titels): bool
    {
        if (! preg_match('/^(\d+(?:\.\d+)*)\s/', trim($titel), $m)) {
            return false;
        }

        foreach ($titels as $ander) {
            if (str_starts_with(trim($ander), $m[1].'.')) {
                return true;
            }
        }

        return false;
    }

    private static function key(array $vlak, string $titel): string
    {
        return ($vlak['id'] ?? '').'|'.$titel;
    }
}
