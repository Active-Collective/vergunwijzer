<?php

namespace Tests\Unit;

use App\Models\Application;
use App\Support\DsoAanvraag;
use Tests\TestCase;

class DsoAanvraagTest extends TestCase
{
    public function test_building_answers_are_extracted_without_personal_data(): void
    {
        $xml = <<<'XML'
<imam:verzoek xmlns:imam="urn:imam" xmlns:vx="urn:vx">
  <vx:verzoeknummer>2026999900101</vx:verzoeknummer>
  <vx:projectactiviteit><vx:activiteitnaam>Bouwactiviteit (omgevingsplan)</vx:activiteitnaam></vx:projectactiviteit>
  <vx:specificatie><vx:vraagtekst>Vink alle werkzaamheden aan die u wilt aanvragen.</vx:vraagtekst><vx:antwoord>Dakkapel plaatsen</vx:antwoord></vx:specificatie>
  <vx:specificatie><vx:vraagtekst>Waar gaat u bouwen?</vx:vraagtekst><vx:antwoord>Aan of op het hoofdgebouw</vx:antwoord></vx:specificatie>
  <vx:specificatie><vx:vraagtekst>Verandert de bruto inhoud van het bouwwerk door de bouwwerkzaamheden?</vx:vraagtekst><vx:antwoord>true</vx:antwoord></vx:specificatie>
  <vx:specificatie><vx:vraagtekst>Wat is de hoogte van het bouwwerk?</vx:vraagtekst><vx:antwoord>0</vx:antwoord></vx:specificatie>
  <vx:specificatie><vx:vraagtekst>Geef de naam van de eigenaar van het bouwwerk.</vx:vraagtekst><vx:antwoord>J. Jansen</vx:antwoord></vx:specificatie>
  <vx:document><vx:bestandsnaam>Tekening dakkapel.pdf</vx:bestandsnaam></vx:document>
</imam:verzoek>
XML;

        $aanvraag = DsoAanvraag::uitXml($xml);
        $tekst = DsoAanvraag::tekst($aanvraag);

        $this->assertSame('2026999900101', $aanvraag['verzoeknummer']);
        $this->assertStringContainsString('Aangevraagde activiteiten: Bouwactiviteit (omgevingsplan)', $tekst);
        $this->assertStringContainsString('Waar gaat u bouwen? Aan of op het hoofdgebouw', $tekst);
        $this->assertStringContainsString('door de bouwwerkzaamheden? ja', $tekst);
        $this->assertStringContainsString('Bijlagen: Tekening dakkapel.pdf', $tekst);
        $this->assertStringNotContainsString('Jansen', $tekst);
        $this->assertStringNotContainsString('hoogte van het bouwwerk', $tekst);
    }

    public function test_the_applicants_explanation_is_used_unless_it_is_a_dash(): void
    {
        $toelichting = fn (string $waarde) => DsoAanvraag::toelichting((new Application)->forceFill(['application_details' => json_encode(['vx_toelichtingVerzoek' => $waarde])]));

        $this->assertSame('Dakopbouw volgens tekening 3.', $toelichting(' Dakopbouw volgens tekening 3. '));
        $this->assertSame('', $toelichting('-'));
        $this->assertSame('', DsoAanvraag::toelichting(new Application));
    }

    public function test_empty_or_broken_xml_gives_no_data(): void
    {
        foreach (['', '   ', '<kapot'] as $xml) {
            $this->assertSame(['verzoeknummer' => null, 'activiteiten' => [], 'vragen' => [], 'bijlagen' => []], DsoAanvraag::uitXml($xml));
        }
    }

    public function test_the_new_building_height_is_taken_from_the_answer(): void
    {
        $hoogte = fn (string $antwoord) => DsoAanvraag::voorinvulling(['activiteiten' => [], 'vragen' => ['Wat is de hoogte van het bouwwerk?' => $antwoord], 'bijlagen' => []])['new_building_height'];

        $this->assertSame(7.5, $hoogte('7,5'));
        $this->assertNull($hoogte('ca. 7 meter'));
        $this->assertSame(2.86, $hoogte('2860'));
        $this->assertSame(7.63, $hoogte('7630'));
        $this->assertNull($hoogte('75'));
        $this->assertNull($hoogte('99000'));
        $this->assertNull(DsoAanvraag::voorinvulling(['activiteiten' => [], 'vragen' => [], 'bijlagen' => []])['new_building_height']);
    }

    public function test_the_dormer_side_follows_from_the_description(): void
    {
        $gevel = fn (string $omschrijving) => DsoAanvraag::voorinvulling(['activiteiten' => [], 'vragen' => ['Beschrijf de werkzaamheden waarvoor u een vergunning aanvraagt in een paar zinnen.' => $omschrijving], 'bijlagen' => []])['dakkapel_gevel'];

        $this->assertSame('voor', $gevel('Het plaatsen van een dakkapel aan de voorzijde van de woning'));
        $this->assertSame('achter', $gevel('Dakkapel op de achtergevel'));
        $this->assertNull($gevel('Dakkapel voor- en achterzijde'));
        $this->assertNull($gevel('Dakkapel plaatsen'));
    }

    public function test_form_fields_follow_from_the_answers(): void
    {
        $aanvraag = fn (array $vragen) => ['activiteiten' => [], 'vragen' => $vragen, 'bijlagen' => []];
        $werk = 'Vink alle werkzaamheden aan die u wilt aanvragen.';

        $this->assertSame(
            ['activity' => 'dakkapel', 'new_building_height' => null, 'dakkapel_gevel' => null, 'is_main_building' => false, 'is_addition_main_building' => true],
            DsoAanvraag::voorinvulling($aanvraag([$werk => 'Dakkapel plaatsen', 'Waar gaat u bouwen?' => 'Aan of op het hoofdgebouw'])),
        );
        $this->assertSame(
            ['activity' => 'aan_en_uitbouw', 'new_building_height' => null, 'dakkapel_gevel' => null, 'is_main_building' => false, 'is_addition_main_building' => false],
            DsoAanvraag::voorinvulling($aanvraag([$werk => 'Aanbouw, uitbouw of bijgebouw (bijbehorend bouwwerk) bouwen', 'Waar gaat u bouwen?' => 'Elders'])),
        );
        // Een aanbouw "aan het hoofdgebouw" blijft een bijbehorend bouwwerk; een dakopbouw hoort bij het hoofdgebouw.
        $this->assertFalse(DsoAanvraag::voorinvulling($aanvraag([$werk => 'Aanbouw, uitbouw of bijgebouw (bijbehorend bouwwerk) bouwen', 'Waar gaat u bouwen?' => 'Aan of op het hoofdgebouw']))['is_main_building']);
        $this->assertTrue(DsoAanvraag::voorinvulling($aanvraag([$werk => 'Aanbouw, uitbouw of bijgebouw (bijbehorend bouwwerk) bouwen', 'Waar gaat u bouwen?' => 'Aan of op het hoofdgebouw', 'Wat gaat u bouwen?' => 'Een dakopbouw']))['is_main_building']);
        // Het hokje "Aanbouw" is ook het dichtstbijzijnde voor een dakopbouw; de omschrijving beslist.
        $aanbouw = 'Aanbouw, uitbouw of bijgebouw (bijbehorend bouwwerk) bouwen';
        $omschrijving = fn (string $tekst, ?string $keuze = null) => DsoAanvraag::voorinvulling($aanvraag([
            ...($keuze ? [$werk => $keuze] : []),
            'Wat gaat u bouwen?' => $tekst,
        ]))['activity'];
        $this->assertSame('dakopbouw', $omschrijving('Het bouwen van een 1e verdieping op een bestaand gebouw', $aanbouw));
        $this->assertSame('dakopbouw', $omschrijving('Wens tot optopping van de woning'));
        $this->assertSame('aan_en_uitbouw', $omschrijving('Verbouwen en uitbreiden woning.'));
        $this->assertSame('dakkapel', $omschrijving('Plaatsen van een dakkapel', 'Andere veranderingen aan bestaande bouwwerken'));
        $this->assertNull($omschrijving('Een dakopbouw en uitbouw aan de achterzijde', $aanbouw));
        // Andere soorten werkzaamheden: niet uit de omschrijving raden.
        $this->assertNull($omschrijving('Overkapping met zonnepanelen', 'Zonnepaneel of zonnecollector plaatsen'));
        // Meerdere soorten werkzaamheden: activiteit niet raden.
        $this->assertNull(DsoAanvraag::voorinvulling($aanvraag([
            $werk => 'Aanbouw, uitbouw of bijgebouw (bijbehorend bouwwerk) bouwen, Dakkapel plaatsen',
        ]))['activity']);
    }
}
