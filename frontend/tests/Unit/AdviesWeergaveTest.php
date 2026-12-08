<?php

namespace Tests\Unit;

use App\Support\AdviesWeergave;
use Tests\TestCase;

class AdviesWeergaveTest extends TestCase
{
    private const ADVIES = "**1. Toepasselijke regelgeving**\n4.2.1 Gebouwen en overkappingen\n\n"
        ."**2. Beoordeling**\n"
        ."- 4.2.1 Gebouwen en overkappingen a: **handmatig**. Controleer of het bouwwerk binnen het bouwvlak valt.\n"
        ."- 4.2.1 Gebouwen en overkappingen b: **voldoet**. Maximum 12; aanvraag 7,5 (7,5 ≤ 12). (vergeleken)\n"
        ."- 13.2.3 Toevoegingen aan het hoofdgebouw c.2: **strijdig**. Maximaal 3 m; opgegeven 4 m. (berekend)\n\n"
        ."**3. Juridisch advies**\nga in overleg met stedenbouw.";

    public function test_advice_is_split_into_articles_parts_and_outcomes(): void
    {
        $advies = AdviesWeergave::ontleed(self::ADVIES);

        $this->assertSame(['4.2.1 Gebouwen en overkappingen', '13.2.3 Toevoegingen aan het hoofdgebouw'], array_keys($advies['artikelen']));
        $this->assertSame(
            ['onderdeel' => 'b', 'uitkomst' => 'voldoet', 'toelichting' => 'Maximum 12; aanvraag 7,5 (7,5 ≤ 12).', 'berekend' => true],
            $advies['artikelen']['4.2.1 Gebouwen en overkappingen'][1],
        );
        $this->assertSame('c.2', $advies['artikelen']['13.2.3 Toevoegingen aan het hoofdgebouw'][0]['onderdeel']);
        $this->assertSame('ga in overleg met stedenbouw.', $advies['advies']);

        $html = (string) AdviesWeergave::html(self::ADVIES, '15-10-2026 14:32');
        $this->assertStringContainsString('Ga in overleg met stedenbouw.', $html);
        $this->assertStringContainsString('1× strijdig', $html);
        $this->assertStringContainsString('Gemaakt op 15-10-2026 14:32', $html);
    }

    public function test_an_advice_without_assessed_parts_is_shown_as_not_tested(): void
    {
        $advies = "**1. Toepasselijke regelgeving**\nGeen van de meegegeven artikelen is als toepasselijk beoordeeld.\n\n**2. Beoordeling**\nEr zijn geen onderdelen beoordeeld.\n\n"
            ."**3. Juridisch advies**\ner is niets getoetst: geen van de gekozen artikelen past bij deze aanvraag. Controleer de artikelselectie.";
        $html = (string) AdviesWeergave::html($advies);

        $this->assertStringContainsString('Niets getoetst', $html);
        $this->assertStringContainsString('Er is niets getoetst', $html);
    }

    public function test_the_full_article_text_is_shown_under_its_article(): void
    {
        $html = (string) AdviesWeergave::html(self::ADVIES, null, ['4.2.1 Gebouwen en overkappingen' => '<div class="tekst">Volledige wettekst 4.2.1</div>']);

        $this->assertSame(1, substr_count($html, 'Volledige artikeltekst'));
        $this->assertStringContainsString('Volledige wettekst 4.2.1', $html);
        $this->assertStringNotContainsString('Volledige artikeltekst', (string) AdviesWeergave::html(self::ADVIES));
    }

    public function test_manual_list_in_the_verdict_becomes_a_count(): void
    {
        $advies = str_replace(
            'ga in overleg met stedenbouw.',
            'de aanvraag is niet in strijd met de getoetste onderdelen, maar moet handmatig worden getoetst op: 4.2.1 Gebouwen en overkappingen a.',
            str_replace('**strijdig**', '**handmatig**', self::ADVIES),
        );

        $this->assertStringContainsString(
            'De aanvraag is niet in strijd met de getoetste onderdelen; 2 onderdelen moeten handmatig worden getoetst.',
            (string) AdviesWeergave::html($advies),
        );
    }

    public function test_advice_text_gets_headings_and_a_list(): void
    {
        $html = (string) AdviesWeergave::tekst(self::ADVIES);

        $this->assertStringContainsString('<h4>2. Beoordeling</h4>', $html);
        $this->assertStringContainsString('<li>4.2.1 Gebouwen en overkappingen a: <strong>handmatig</strong>', $html);
        $this->assertStringContainsString('<p>Ga in overleg met stedenbouw.</p>', $html);
    }

    public function test_older_advice_formats_fall_back_to_markdown(): void
    {
        $this->assertNull(AdviesWeergave::html("1. Welke regels zijn van toepassing?\nArtikel 13.2.2"));
    }

    public function test_articles_are_grouped_per_plan(): void
    {
        $herkomst = [
            '4.2.1 Gebouwen en overkappingen' => [['plan' => 'Haven De Pijp', 'bestemming' => 'Bedrijf - Haven']],
            '13.2.3 Toevoegingen aan het hoofdgebouw' => [['plan' => 'Woongebied Oost', 'bestemming' => 'Wonen']],
        ];
        $html = (string) AdviesWeergave::html(self::ADVIES, null, [], $herkomst);

        $this->assertLessThan(strpos($html, 'Woongebied Oost'), strpos($html, 'Haven De Pijp'));
        $this->assertLessThan(strpos($html, '13.2.3 Toevoegingen'), strpos($html, 'Woongebied Oost'));
        $this->assertStringContainsString('· Wonen', $html);
        // Zonder herkomst (ouder advies) geen plankoppen.
        $this->assertStringNotContainsString('Overig', (string) AdviesWeergave::html(self::ADVIES));
    }

    public function test_the_permit_free_section_is_shown_apart_and_does_not_change_the_verdict(): void
    {
        $advies = self::ADVIES."\n\n**4. Vergunningvrij bouwen**\n"
            ."Dakkapel in het achterdakvlak (Bbl art. 2.29 b): kan vergunningvrij zijn als de handmatige onderdelen voldoen.\n"
            ."- b.1: **handmatig**. Controleer op tekening of de dakkapel een plat dak heeft.\n"
            .'- b.2: **voldoet**. Ten hoogste 1,75 m; opgegeven 1,5 m. (berekend)';

        $ontleed = AdviesWeergave::ontleed($advies);
        $this->assertSame('ga in overleg met stedenbouw.', $ontleed['advies']);
        $this->assertCount(1, $ontleed['vergunningvrij']);
        $this->assertSame('Dakkapel in het achterdakvlak (Bbl art. 2.29 b)', $ontleed['vergunningvrij'][0]['naam']);
        $this->assertSame('voldoet', $ontleed['vergunningvrij'][0]['onderdelen'][1]['uitkomst']);
        $this->assertTrue($ontleed['vergunningvrij'][0]['onderdelen'][1]['berekend']);

        $html = (string) AdviesWeergave::html($advies);
        $this->assertStringContainsString('Vergunningvrij bouwen', $html);
        $this->assertStringContainsString('1× strijdig', $html);
        $this->assertStringNotContainsString('2× voldoet', $html);
        // Zonder de sectie verandert er niets.
        $this->assertSame([], AdviesWeergave::ontleed(self::ADVIES)['vergunningvrij']);
    }
}
