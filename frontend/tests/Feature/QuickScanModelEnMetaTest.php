<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplicationAdvice;
use App\Models\ApplicationCategory;
use App\Models\AppSetting;
use App\Services\ExternalApiService;
use App\Services\QuickScanClient;
use App\Services\QuickScanConfigClient;
use App\Support\AdviesInvoer;
use App\Support\FeedbackExport;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class QuickScanModelEnMetaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        config()->set('services.quickscan.url', 'https://quickscan.example.test/api');
        config()->set('services.quickscan.model', 'terugval-model');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        QuickScanClient::$handler = null;
        parent::tearDown();
    }

    private function advies(array $extra = []): ApplicationAdvice
    {
        ApplicationCategory::firstOrCreate(['name' => 'Vergunningsaanvraag']);
        $application = Application::create(['description' => 'test', 'status' => 'open', 'case_number' => '2026OV0002', 'dso_number' => 222, 'application_category_id' => 1]);

        return ApplicationAdvice::create(array_merge([
            'application_id' => $application->id,
            'advice_output' => 'Het advies',
            'activity' => 'dakkapel',
            'quickscan_request' => ['model' => 'aanvraag-model', 'application_details' => 'tekst'],
        ], $extra));
    }

    public function test_the_default_model_comes_from_the_settings(): void
    {
        AppSetting::put('llm.model', 'model-uit-instelling', 'seed');
        Http::fake();

        $this->assertSame('model-uit-instelling', (new QuickScanConfigClient)->standaardModel());
        Http::assertNothingSent();
    }

    public function test_the_model_falls_back_without_a_setting(): void
    {
        $client = new QuickScanConfigClient;
        $this->assertSame('terugval-model', $client->standaardModel());
        $this->assertSame(['terugval-model'], $client->modellen());

        config()->set('services.quickscan.model', null);
        $this->assertSame('gemma4:e4b', $client->standaardModel());
    }

    public function test_the_model_list_comes_from_the_settings_and_always_contains_the_default(): void
    {
        AppSetting::put('llm.model', 'model-a', 'seed');
        AppSetting::put('llm.modellen', json_encode(['model-b', 'model-c']), 'seed');

        $this->assertSame(['model-a', 'model-b', 'model-c'], (new QuickScanConfigClient)->modellen());
    }

    public function test_meta_from_advice_status_is_kept_and_reset_for_the_next_advice(): void
    {
        config()->set('services.quickscan.poll_seconds', 0);
        $meta = ['model' => 'gemma-x', 'prompt_versies' => ['prompt.toets' => 7, 'prompt.eindadvies' => 3]];
        QuickScanClient::$handler = new MockHandler([
            new Response(202, [], json_encode(['job_id' => 'j1'])),
            new Response(200, [], json_encode(['status' => 'done', 'advice' => 'tekst', 'meta' => $meta])),
            new Response(202, [], json_encode(['job_id' => 'j2'])),
            new Response(200, [], json_encode(['status' => 'done', 'advice' => 'oud antwoord zonder meta'])),
        ]);
        ApplicationCategory::firstOrCreate(['name' => 'Vergunningsaanvraag']);
        $application = new Application;
        $application->forceFill([
            'id' => 5,
            'relevant_rules' => json_encode(['12.2.3 Artikel' => ['regels' => 'tekst']]),
            'application_details' => json_encode(['vx_project' => ['vx_omschrijving' => 'omschrijving']]),
            'street' => 'Teststraat',
            'house_number' => '1',
        ]);
        $service = new ExternalApiService;

        $this->assertSame('tekst', $service->generateAdvice($application, 'details', 'gemma-x', explicitArticles: true));
        $this->assertSame($meta, $service->laatsteAdviesMeta());

        $this->assertSame('oud antwoord zonder meta', $service->generateAdvice($application, 'details', 'gemma-x', explicitArticles: true));
        $this->assertNull($service->laatsteAdviesMeta());
    }

    public function test_the_summary_shows_model_and_prompt_versions_from_the_meta(): void
    {
        $advies = $this->advies(['quickscan_meta' => ['model' => 'gemma-x', 'prompt_versies' => ['prompt.toets' => 7, 'llm.model' => 2]]]);

        $samenvatting = AdviesInvoer::samenvatting($advies->fresh());
        $this->assertSame('gemma-x', $samenvatting['Model']);
        $this->assertSame('prompt.toets v7, llm.model v2', $samenvatting['Prompt-versies']);

        $html = View::make('components.advies-context', ['advies' => $advies->fresh(), 'adviesHtml' => 'x', 'toonFeedback' => false])->render();
        $this->assertStringContainsString('Prompt-versies', $html);
        $this->assertStringContainsString('prompt.toets v7', $html);

        $stream = fopen('php://memory', 'w+');
        $advies->feedbacks()->create(['user_id' => null, 'body' => 'feedback']);
        FeedbackExport::schrijf($stream, \App\Models\AdviceFeedback::query());
        rewind($stream);
        $this->assertStringContainsString('Prompt-versies: prompt.toets v7, llm.model v2', stream_get_contents($stream));
    }

    public function test_an_advice_without_meta_still_renders_with_the_model_of_the_request(): void
    {
        $advies = $this->advies();

        $samenvatting = AdviesInvoer::samenvatting($advies->fresh());
        $this->assertSame('aanvraag-model', $samenvatting['Model']);
        $this->assertArrayNotHasKey('Prompt-versies', $samenvatting);
        $this->assertNull($advies->fresh()->quickscan_meta);

        $html = View::make('components.advies-context', ['advies' => $advies->fresh(), 'adviesHtml' => 'x', 'toonFeedback' => false])->render();
        $this->assertStringNotContainsString('Prompt-versies', $html);
    }
}
