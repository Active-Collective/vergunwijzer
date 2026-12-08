<?php

namespace Tests\Feature;

use Tests\TestCase;

class UpstreamDataWarningTest extends TestCase
{
    public function test_warning_explains_that_partial_data_cannot_be_used_for_advice(): void
    {
        $this->view('components.upstream-data-warning')
            ->assertSee('De QuickScan kon niet alle externe gegevens ophalen.')
            ->assertSee('Haal de data opnieuw op voordat je een advies genereert.');
    }

    public function test_the_manual_check_notice_lists_the_downloads(): void
    {
        $this->view('components.handmatige-toets', [
            'variant' => 'info',
            'titel' => 'Handmatige toets: plan niet digitaal beschikbaar',
            'tekst' => 'Toets aan de analoge plannen.',
            'bestanden' => [['naam' => 'Plankaart', 'url' => '/downloads/plankaart.pdf', 'bestand' => 'plankaart.pdf', 'omvang' => '4,3 MB']],
        ])
            ->assertSee('Handmatige toets: plan niet digitaal beschikbaar')
            ->assertSee('Plankaart')
            ->assertSee('PDF · 4,3 MB')
            ->assertSee('Toets aan de analoge plannen.');
    }
}
