<?php

namespace Tests\Unit;

use App\Support\VergunningVrij;
use Tests\TestCase;

class VergunningVrijTest extends TestCase
{
    public function test_the_two_articles_are_cut_out_of_the_dso_texts(): void
    {
        $regeldata = ['regelteksten_results' => [
            'Samenvatting van iets anders',
            "Artikel 22.26 Binnenplanse vergunning\nHet is verboden.\nArtikel 22.27 Uitzonderingen op vergunningplicht artikel 22.26 – omgevingsplan onverminderd van toepassing\nHet verbod geldt niet voor: a. een bijbehorend bouwwerk, als wordt voldaan aan de volgende eisen: 1. op de grond staand;\nArtikel 22.28 Iets anders\nGeen onderdeel.",
            "Artikel 2.28 Iets\nArtikel 2.29 (vergunningvrije omgevingsplanactiviteiten met betrekking tot bouwwerken) Het verbod geldt niet voor: b. een dakkapel in het achterdakvlak\nArtikel 2.30 Volgende",
        ]];

        $teksten = VergunningVrij::teksten($regeldata);

        $this->assertStringContainsString('een bijbehorend bouwwerk', $teksten['omgevingsplan']);
        $this->assertStringNotContainsString('Geen onderdeel', $teksten['omgevingsplan']);
        $this->assertStringContainsString('een dakkapel in het achterdakvlak', $teksten['bbl']);
        $this->assertStringNotContainsString('Volgende', $teksten['bbl']);
        $this->assertSame(['bbl' => null, 'omgevingsplan' => null], VergunningVrij::teksten([]));
    }
}
