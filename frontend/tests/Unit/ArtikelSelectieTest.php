<?php

namespace Tests\Unit;

use App\Support\ArtikelSelectie;
use Tests\TestCase;

class ArtikelSelectieTest extends TestCase
{
    private function wonen(): array
    {
        return ['id' => 'w', 'naam' => 'Wonen (enkelbestemming)', 'teksten' => [[
            '12.1 Bestemmingsomschrijving' => 'omschrijving',
            '12.2.1 Algemeen' => 'algemeen',
            '12.2.2 Hoofdgebouwen' => 'hoofdgebouwen',
            '12.2.3 Toevoegingen aan het hoofdgebouw' => 'dakkapel',
            '12.2.5 Overige bebouwing' => 'overig',
            '12.3.2 Bed & Breakfast' => 'b&b',
        ]]];
    }

    private function bedrijf(): array
    {
        return ['id' => 'b', 'naam' => 'Bedrijf - Haven (enkelbestemming)', 'teksten' => [[
            '4.1 Bestemmingsomschrijving' => 'omschrijving',
            '4.2 Bouwregels' => 'alles',
            '4.2.1 Gebouwen en overkappingen' => 'max 12 m',
            '4.2.2 Bouwwerken, geen gebouwen zijnde' => 'hekken',
            '4.3 Specifieke gebruiksregels' => 'gebruik',
            'Artikel 4 Bedrijf - Haven' => 'hoofdstuk',
        ]]];
    }

    public function test_defaults_follow_the_activity_and_checkboxes(): void
    {
        $vlakken = [$this->wonen()];

        $this->assertSame(['w|12.2.3 Toevoegingen aan het hoofdgebouw'], ArtikelSelectie::defaults($vlakken, ['w'], 'dakkapel', false, true));
        $this->assertSame(['w|12.2.2 Hoofdgebouwen'], ArtikelSelectie::defaults($vlakken, ['w'], 'aan_en_uitbouw', true, false));
        $this->assertSame(['w|12.2.5 Overige bebouwing'], ArtikelSelectie::defaults($vlakken, ['w'], 'aan_en_uitbouw', false, false));
        $this->assertSame(['w|12.2.2 Hoofdgebouwen'], ArtikelSelectie::defaults($vlakken, ['w'], 'dakopbouw', false, false));
    }

    public function test_other_plans_fall_back_to_building_rules_without_headings_or_parents(): void
    {
        $this->assertSame(
            ['b|4.2.1 Gebouwen en overkappingen'],
            ArtikelSelectie::defaults([$this->bedrijf(), $this->wonen()], ['b'], 'dakopbouw', false, false),
        );
        $this->assertSame(
            ['b|4.2.1 Gebouwen en overkappingen', 'b|4.2.2 Bouwwerken, geen gebouwen zijnde'],
            ArtikelSelectie::defaults([$this->bedrijf()], ['b'], null, false, false),
        );
    }

    public function test_options_and_texts_use_the_vlak_and_title(): void
    {
        $options = ArtikelSelectie::options([$this->bedrijf()]);

        $this->assertSame('Bedrijf - Haven · 4.2.1 Gebouwen en overkappingen', $options['b|4.2.1 Gebouwen en overkappingen']);
        $this->assertSame(
            ['4.2.1 Gebouwen en overkappingen' => 'max 12 m'],
            ArtikelSelectie::teksten([$this->bedrijf(), $this->wonen()], ['b|4.2.1 Gebouwen en overkappingen']),
        );
    }

    public function test_article_text_is_split_into_lettered_parts(): void
    {
        $split = ArtikelSelectie::onderdelen('Voor hoofdgebouwen geldt: a.binnen het bouwvlak; b.max 10 m; c.het bepaalde onder b. geldt niet hier; d.goothoogte 6 m');

        $this->assertSame('Voor hoofdgebouwen geldt:', $split['intro']);
        $this->assertSame(['a', 'b', 'c', 'd'], array_keys($split['delen']));
        $this->assertSame('het bepaalde onder b. geldt niet hier;', $split['delen']['c']);
        $this->assertSame([], ArtikelSelectie::onderdelen('Geen onderdelen.')['delen']);
    }

    public function test_options_are_grouped_by_bestemming_without_duplicates(): void
    {
        $tweedeWonen = ['id' => 'w2'] + $this->wonen();
        $labels = array_values(ArtikelSelectie::options([$this->wonen(), $this->bedrijf(), $tweedeWonen]));

        $this->assertSame('Bedrijf - Haven · 4.1 Bestemmingsomschrijving', $labels[0]);
        $this->assertSame('Wonen · 12.3.2 Bed & Breakfast', end($labels));
        $this->assertSame(array_unique($labels), $labels);
        $this->assertSame(
            ['w|12.2.2 Hoofdgebouwen'],
            ArtikelSelectie::defaults([$this->wonen(), $tweedeWonen], ['w', 'w2'], 'dakopbouw', false, false),
        );
    }

    public function test_the_plan_of_a_zone_comes_from_the_document_names_or_the_plan_code(): void
    {
        $vlak = fn (string $plan) => ['id' => 'x', 'naam' => 'Wonen (enkelbestemming)', 'tekst_urls' => ["https://www.ruimtelijkeplannen.nl/documents/NL.IMRO.9999.{$plan}-VG01/r_x.html"], 'teksten' => [['13.2.2 Hoofdgebouwen' => 'tekst']]];
        $documenten = ['Omgevingsplan gemeente Voorbeeld', 'Haven Noord - Kade'];

        $this->assertSame('Haven Noord - Kade', ArtikelSelectie::plan($vlak('BPhavennoord'), $documenten));
        $this->assertSame('Woongebied Oost', ArtikelSelectie::plan($vlak('BPWoongebiedOost'), $documenten));
        $this->assertSame('Overig', ArtikelSelectie::plan(['tekst_urls' => []]));
        $this->assertSame(
            ['13.2.2 Hoofdgebouwen' => [['plan' => 'Woongebied Oost', 'bestemming' => 'Wonen']]],
            ArtikelSelectie::herkomst([$vlak('BPWoongebiedOost')], $documenten, ['x|13.2.2 Hoofdgebouwen']),
        );
    }

    public function test_zones_are_grouped_per_plan_and_rarely_tested_articles_are_separate(): void
    {
        $vlak = fn (string $id, string $plan, string $naam, string $type, float $overlap) => [
            'id' => $id, 'naam' => $naam, 'type' => $type, 'overlap_share' => $overlap,
            'tekst_urls' => ["https://x.nl/documents/NL.IMRO.9999.{$plan}-VG01/r.html"],
            'teksten' => [['1.1 Bestemmingsomschrijving' => 'o', '1.2.1 Gebouwen' => 'b']],
        ];
        $groepen = ArtikelSelectie::groepen([
            $vlak('d', 'BPWoongebiedOost', 'Archeologie (dubbelbestemming)', 'dubbelbestemming', 1),
            $vlak('a', 'BPWoongebiedOost', 'Wonen (enkelbestemming)', 'enkelbestemming', 0.9),
            $vlak('b', 'BPWoongebiedWest', 'Verkeer (enkelbestemming)', 'enkelbestemming', 0.1),
        ], []);

        $this->assertSame(['Wonen', 'Archeologie', 'Verkeer'], array_column($groepen, 'bestemming'));
        $this->assertSame(['Woongebied Oost', 'Woongebied Oost', 'Woongebied West'], array_column($groepen, 'plan'));
        $this->assertSame(['a|1.2.1 Gebouwen' => '1.2.1 Gebouwen'], $groepen[0]['artikelen']);
        $this->assertSame(['a|1.1 Bestemmingsomschrijving' => '1.1 Bestemmingsomschrijving'], $groepen[0]['overig']);
    }

    public function test_plan_articles_follow_the_plans_of_the_chosen_zones(): void
    {
        $vlak = fn (string $id, string $plan) => ['id' => $id, 'tekst_urls' => ["https://x.nl/documents/{$plan}/r.html"]];
        $regeldata = [
            'bestemmings_vlakken_results' => [$vlak('a', 'PLAN-OOST'), $vlak('b', 'PLAN-WEST')],
            'plan_artikelen' => ['PLAN-OOST' => ['naam' => 'Oost'], 'PLAN-WEST' => ['naam' => 'West'], 'PLAN-ANDERS' => ['naam' => 'x']],
        ];

        $this->assertSame(['PLAN-OOST' => ['naam' => 'Oost']], ArtikelSelectie::planArtikelen($regeldata, ['a']));
        $this->assertSame(['PLAN-OOST', 'PLAN-WEST'], array_keys(ArtikelSelectie::planArtikelen($regeldata, [])));
        // Rule data van vóór deze gegevens: niets meesturen.
        $this->assertSame([], ArtikelSelectie::planArtikelen(['bestemmings_vlakken_results' => [$vlak('a', 'P')]], ['a']));
    }

    public function test_a_known_activity_keeps_its_default_and_only_takes_other_zones_from_the_ai(): void
    {
        $wonen = $this->wonen();
        $verkeer = ['id' => 'v', 'naam' => 'Verkeer (enkelbestemming)', 'teksten' => [['10.2.2 Gebouwen' => 'x']]];
        $vlakken = [$wonen, $verkeer];
        $ai = ['w|12.2.2 Hoofdgebouwen', 'w|12.2.3 Toevoegingen aan het hoofdgebouw', 'v|10.2.2 Gebouwen'];

        // Dakkapel: 12.2.3 uit de standaardkeuze; "Hoofdgebouwen" van dezelfde bestemming valt af, een ander vlak blijft.
        $this->assertSame(['w|12.2.3 Toevoegingen aan het hoofdgebouw', 'v|10.2.2 Gebouwen'], ArtikelSelectie::keuze($vlakken, ['w', 'v'], $ai, 'dakkapel', false, true));
        // Zonder activiteit of zonder AI-keuze: ongewijzigd.
        $this->assertSame($ai, ArtikelSelectie::keuze($vlakken, ['w', 'v'], $ai, null, false, false));
        $this->assertSame(['w|12.2.3 Toevoegingen aan het hoofdgebouw'], ArtikelSelectie::keuze([$wonen], ['w'], [], 'dakkapel', false, true));
    }

    public function test_a_wide_dormer_also_brings_in_the_main_building_article(): void
    {
        $vlakken = [$this->wonen()];
        $gekozen = ['w|12.2.3 Toevoegingen aan het hoofdgebouw'];
        $met = fn (?string $activity, array $maten, ?string $extra) => ArtikelSelectie::metHoofdgebouwBijBredeDakkapel($vlakken, $gekozen, $activity, $maten, $extra);
        $erbij = ['w|12.2.3 Toevoegingen aan het hoofdgebouw', 'w|12.2.2 Hoofdgebouwen'];

        $this->assertSame($erbij, $met('dakkapel', ['breedte' => '6,4', 'dakvlakbreedte' => '8'], null));
        $this->assertSame($erbij, $met('dakkapel', [], 'De dakkapel is meer dan de helft van het dakvlak.'));
        $this->assertSame($gekozen, $met('dakkapel', ['breedte' => '2,7', 'dakvlakbreedte' => '8'], null));
        $this->assertSame($gekozen, $met('dakopbouw', ['breedte' => '6,4', 'dakvlakbreedte' => '8'], null));
        $this->assertSame($gekozen, $met('dakkapel', [], 'Dakkapel aan de voorzijde.'));
    }

    public function test_a_dormer_in_a_plan_without_additions_article_uses_the_article_that_mentions_dormers(): void
    {
        $plan = ['id' => 'p', 'naam' => 'Wonen (enkelbestemming)', 'teksten' => [[
            '16.2.2 Hoofdgebouwen' => 'Voor hoofdgebouwen geldt: een dakkapel mag ten hoogste 1,75 m hoog zijn.',
            '16.2.3 Bijgebouwen, aan- en uitbouwen en overkappingen' => 'Bijgebouwen zijn maximaal 3 m hoog.',
        ]]];

        $this->assertSame(['p|16.2.2 Hoofdgebouwen'], ArtikelSelectie::defaults([$plan], ['p'], 'dakkapel', false, true));
        // Noemt geen enkel artikel de dakkapel, dan blijft de algemene terugval.
        $plan['teksten'][0]['16.2.2 Hoofdgebouwen'] = 'Voor hoofdgebouwen geldt: maximaal 9 m hoog.';
        $this->assertSame(['p|16.2.2 Hoofdgebouwen', 'p|16.2.3 Bijgebouwen, aan- en uitbouwen en overkappingen'], ArtikelSelectie::defaults([$plan], ['p'], 'dakkapel', false, true));
    }
}
