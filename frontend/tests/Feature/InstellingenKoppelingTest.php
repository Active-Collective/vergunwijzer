<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Services\ExternalApiService;
use App\Services\QuickScanClient;
use App\Services\QuickScanInstellingen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class InstellingenKoppelingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.quickscan.url', 'https://quickscan.example.test/api');
        Cache::flush();
    }

    public function test_the_envelope_has_every_setting_with_its_latest_version(): void
    {
        AppSetting::put('prompt.toets', 'eerste', 'seed');
        AppSetting::put('prompt.toets', 'tweede', 'scherm');
        AppSetting::put('gemeente', '{"a":1}', 'seed');
        $laatste = AppSetting::versies('prompt.toets')->first()->id;

        $envelop = QuickScanInstellingen::envelop();

        $this->assertSame(['waarde' => 'tweede', 'versie' => $laatste], $envelop['prompt.toets']);
        $this->assertSame('{"a":1}', $envelop['gemeente']['waarde']);
        $this->assertIsInt($envelop['gemeente']['versie']);
    }

    public function test_the_envelope_is_empty_without_settings(): void
    {
        $this->assertSame([], QuickScanInstellingen::envelop());
    }

    public function test_the_article_proposal_sends_the_settings_along(): void
    {
        AppSetting::put('prompt.artikelvoorstel', 'voorstel {lijst}', 'seed');
        $verzonden = [];
        QuickScanClient::$handler = function ($request) use (&$verzonden) {
            $verzonden[] = json_decode((string) $request->getBody(), true);

            return new \GuzzleHttp\Psr7\Response(200, [], json_encode(['voorstel' => ['w|1' => ['voorstel' => true, 'reden' => 'r']]]));
        };

        try {
            (new ExternalApiService)->proposeArticles([['sleutel' => 'w|1', 'titel' => 'T']], 'details', 'omschrijving', '', 'model-x');
        } finally {
            QuickScanClient::$handler = null;
        }

        $this->assertSame('voorstel {lijst}', $verzonden[0]['instellingen']['prompt.artikelvoorstel']['waarde']);
        $this->assertSame('model-x', $verzonden[0]['model']);
    }
}
