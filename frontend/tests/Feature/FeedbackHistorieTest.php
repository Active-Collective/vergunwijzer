<?php

namespace Tests\Feature;

use App\Filament\Resources\AdviceFeedbackResource\Pages\ListAdviceFeedback;
use App\Filament\Resources\AdviceFeedbackResource\Pages\ViewAdviceFeedback;
use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Jobs\ProcessAdvice;
use App\Models\AdviceFeedback;
use App\Models\Application;
use App\Models\ApplicationAdvice;
use App\Models\ApplicationCategory;
use App\Models\User;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\ExternalApiService;
use App\Support\AdviesInvoer;
use App\Support\AdviesWeergave;
use App\Support\FeedbackExport;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class FeedbackHistorieTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private function aanvraag(): Application
    {
        Event::fake();
        Storage::fake('local');
        config()->set('services.quickscan.url', 'https://quickscan.example.test');
        Gate::before(fn () => true);
        $this->user = User::factory()->create(['name' => 'Behandelaar Een']);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        ApplicationCategory::firstOrCreate(['name' => 'Vergunningsaanvraag']);
        $application = Application::create(['description' => 'test', 'status' => 'open', 'case_number' => '2026OV0001', 'dso_number' => 111, 'application_category_id' => 1]);
        $application->forceFill(['rule_data_path' => "rule_data/{$application->id}.json"])->saveQuietly();
        Storage::disk('local')->put("rule_data/{$application->id}.json", json_encode([
            'result_status' => 'complete',
            'bestemmings_vlakken_results' => [['id' => 'w', 'naam' => 'Wonen (enkelbestemming)', 'type' => 'enkelbestemming', 'teksten' => [
                ['12.2.3 Toevoegingen aan het hoofdgebouw' => 'c.een dakkapel mag worden gebouwd'],
            ]]],
        ]));

        return $application;
    }

    private function advies(Application $application, string $uitvoer, array $extra = []): ApplicationAdvice
    {
        return ApplicationAdvice::create(array_merge([
            'application_id' => $application->id,
            'advice_output' => $uitvoer,
            'activity' => 'dakkapel',
            'extra_information' => 'Het betreft een dakkapel voor.',
            'quickscan_request' => [
                'model' => 'gemma4:e4b',
                'application_details' => 'realiseren van een dakkapel',
                'relevant_rules' => json_encode(['12.2.3 Toevoegingen aan het hoofdgebouw' => 'tekst'], JSON_UNESCAPED_UNICODE),
                'measurements' => ['gevel' => 'voor'],
            ],
        ], $extra));
    }

    public function test_the_exact_request_to_quick_scan_is_kept_with_the_advice(): void
    {
        $application = $this->aanvraag();
        $aanvraag = ['model' => 'gemma4:e4b', 'relevant_rules' => '{"12.2.3 Toevoegingen aan het hoofdgebouw":"x"}', 'extra_information' => 'Belangrijk: ...'];
        $api = Mockery::mock(ExternalApiService::class);
        $api->shouldReceive('generateAdvice')->once()->andReturn("**1. Toepasselijke regelgeving**\n12.2.3\n\n**2. Beoordeling**\n\n**3. Juridisch advies**\nok");
        $api->shouldReceive('laatsteAdviesAanvraag')->andReturn($aanvraag);
        $api->shouldReceive('laatsteAdviesMeta')->andReturn(null);

        (new ProcessAdvice($application, [
            'activity' => 'dakkapel',
            'rules' => ['bestemmingsvlakken' => ['w'], 'artikelen' => ['w|12.2.3 Toevoegingen aan het hoofdgebouw']],
        ]))->handle($api, app(ApplicationRuleDataReviewService::class));

        $advies = $application->advices()->first();
        $this->assertSame($aanvraag, $advies->quickscan_request);
        $this->assertSame(['12.2.3 Toevoegingen aan het hoofdgebouw'], AdviesInvoer::artikelen($advies));
    }

    public function test_the_quickscan_meta_is_kept_with_the_advice(): void
    {
        $application = $this->aanvraag();
        $meta = ['model' => 'gemma-x', 'prompt_versies' => ['prompt.toets' => 7]];
        $api = Mockery::mock(ExternalApiService::class);
        $api->shouldReceive('generateAdvice')->once()->andReturn("**1. Toepasselijke regelgeving**\n12.2.3\n\n**2. Beoordeling**\n\n**3. Juridisch advies**\nok");
        $api->shouldReceive('laatsteAdviesAanvraag')->andReturn(['model' => 'gemma4:e4b']);
        $api->shouldReceive('laatsteAdviesMeta')->andReturn($meta);

        (new ProcessAdvice($application, [
            'activity' => 'dakkapel',
            'rules' => ['bestemmingsvlakken' => ['w'], 'artikelen' => ['w|12.2.3 Toevoegingen aan het hoofdgebouw']],
        ]))->handle($api, app(ApplicationRuleDataReviewService::class));

        $advies = $application->advices()->first();
        $this->assertSame($meta, $advies->quickscan_meta);
        $this->assertSame('prompt.toets v7', AdviesInvoer::samenvatting($advies)['Prompt-versies']);
    }

    public function test_the_selected_articles_are_read_from_both_storage_formats(): void
    {
        $application = $this->aanvraag();
        $artikelen = ['bestemmingsvlakken' => ['w'], 'artikelen' => ['w|12.2.3 Toevoegingen aan het hoofdgebouw']];
        // Nieuwe adviezen bewaren een array, oudere een dubbel gecodeerde json-string.
        $nieuw = $this->advies($application, 'x', ['quickscan_request' => null, 'selected_rules' => $artikelen]);
        $oud = $this->advies($application, 'x', ['quickscan_request' => null, 'selected_rules' => json_encode($artikelen)]);
        $leeg = $this->advies($application, 'x', ['quickscan_request' => null, 'selected_rules' => null]);

        $this->assertSame(['12.2.3 Toevoegingen aan het hoofdgebouw'], AdviesInvoer::artikelen($nieuw));
        $this->assertSame(['12.2.3 Toevoegingen aan het hoofdgebouw'], AdviesInvoer::artikelen($oud));
        $this->assertSame([], AdviesInvoer::artikelen($leeg));
    }

    public function test_the_summary_uses_the_stored_request_and_falls_back_for_older_advices(): void
    {
        $application = $this->aanvraag();
        $nieuw = $this->advies($application, 'x', ['dakkapel_maten' => ['gevel' => 'voor', 'breedte' => '2.7']]);
        $oud = $this->advies($application, 'x', ['quickscan_request' => null, 'selected_rules' => json_encode(['artikelen' => ['w|12.2.3 Toevoegingen aan het hoofdgebouw']])]);

        $samenvatting = AdviesInvoer::samenvatting($nieuw);
        $this->assertSame('Dakkapel', $samenvatting['Activiteit']);
        $this->assertSame('gemma4:e4b', $samenvatting['Model']);
        $this->assertStringContainsString('breedte dakkapel 2.7 m', $samenvatting['Dakkapelmaten']);
        $this->assertStringContainsString('"relevant_rules": {', AdviesInvoer::volledigeAanvraag($nieuw));

        $this->assertSame('12.2.3 Toevoegingen aan het hoofdgebouw', AdviesInvoer::samenvatting($oud)['Getoetste artikelen']);
        $this->assertNull(AdviesInvoer::volledigeAanvraag($oud));
        $this->assertArrayNotHasKey('Model', AdviesInvoer::samenvatting($oud));
    }

    public function test_the_feedback_button_is_offered_after_an_advice_and_the_modal_context_shows_input_advice_and_earlier_feedback(): void
    {
        $application = $this->aanvraag();
        $page = Livewire::test(EditApplication::class, ['record' => $application->getKey()])->instance();
        $knop = fn () => collect((new \ReflectionMethod($page, 'getFormActions'))->invoke($page))->first(fn ($a) => $a->getName() === 'feedback');
        $this->assertTrue($knop()->isHidden(), 'zonder advies geen feedbackknop');

        $advies = $this->advies($application, 'Het advies over de dakkapel');
        $advies->feedbacks()->create(['user_id' => $this->user->id, 'body' => 'Eerdere feedback over c.2']);
        $page = Livewire::test(EditApplication::class, ['record' => $application->getKey()])->instance();
        $this->assertFalse($knop()->isHidden());

        $html = view('components.advies-context', [
            'advies' => $advies->load('feedbacks.user'),
            'adviesHtml' => AdviesWeergave::tekst($advies->advice_output),
            'toonFeedback' => true,
        ])->render();
        $this->assertStringContainsString('Input (naar de quick-scan)', $html);
        $this->assertStringContainsString('Het betreft een dakkapel voor.', $html);
        $this->assertStringContainsString('Volledige aanvraag (JSON)', $html);
        $this->assertStringContainsString('Het advies over de dakkapel', $html);
        $this->assertStringContainsString('Eerdere feedback over c.2', $html);
        $this->assertStringContainsString('Behandelaar Een', $html);
    }

    public function test_feedback_is_added_without_overwriting_and_an_empty_one_is_ignored(): void
    {
        $application = $this->aanvraag();
        $advies = $this->advies($application, 'Het advies');
        $advies->feedbacks()->create(['user_id' => $this->user->id, 'body' => 'Eerdere feedback']);

        Livewire::test(EditApplication::class, ['record' => $application->getKey()])
            ->call('saveFeedback', 'Nieuwe feedback')
            ->call('saveFeedback', '   ')
            ->assertNotified('Feedback opgeslagen');

        $this->assertSame(['Eerdere feedback', 'Nieuwe feedback'], $advies->feedbacks()->pluck('body')->all());
        $this->assertSame($this->user->id, $advies->feedbacks()->latest('id')->first()->user_id);
    }

    public function test_a_new_advice_keeps_the_old_feedback_visible_in_the_history(): void
    {
        $application = $this->aanvraag();
        $oud = $this->advies($application, 'Eerste advies tekst');
        $oud->feedbacks()->create(['user_id' => $this->user->id, 'body' => 'Feedback op het eerste advies']);
        $this->advies($application, 'Tweede advies tekst', ['extra_information' => 'Aangepaste extra informatie']);

        Livewire::test(EditApplication::class, ['record' => $application->getKey()])
            ->assertSee('Adviesgeschiedenis')
            ->assertSee('Eerste advies tekst')
            ->assertSee('Feedback op het eerste advies')
            ->assertSee('Tweede advies tekst')
            ->assertSee('Aangepaste extra informatie');

        // Feedback op het nieuwe advies komt erbij; die op het eerste blijft bij het eerste.
        Livewire::test(EditApplication::class, ['record' => $application->getKey()])->call('saveFeedback', 'Feedback op het tweede advies');

        $this->assertSame(1, $oud->feedbacks()->count());
        $this->assertSame(2, AdviceFeedback::count());
        $this->assertSame('Feedback op het tweede advies', $application->lastGeneratedAdvice()->feedbacks()->first()->body);
    }

    public function test_the_overview_lists_feedback_with_a_detail_page_and_a_csv_export(): void
    {
        $application = $this->aanvraag();
        $advies = $this->advies($application, "**1. Toepasselijke regelgeving**\n12.2.3 Toevoegingen\n\n**3. Juridisch advies**\nbeoordeling X");
        $feedback = $advies->feedbacks()->create(['user_id' => $this->user->id, 'body' => 'Klopt niet, c.2 mist']);
        $advies->feedbacks()->create(['user_id' => $this->user->id, 'body' => '=SOM(1+1)']);

        Livewire::test(ListAdviceFeedback::class)
            ->assertCanSeeTableRecords(AdviceFeedback::all())
            ->assertSee('Klopt niet, c.2 mist')
            ->assertSee('2026OV0001');

        Livewire::test(ViewAdviceFeedback::class, ['record' => $feedback->getKey()])
            ->assertSee('Klopt niet, c.2 mist')
            ->assertSee('Input (naar de quick-scan)')
            ->assertSee('Gegeven advies');

        Livewire::test(ListAdviceFeedback::class)
            ->callAction('exporteer')
            ->assertFileDownloaded('feedback-'.now()->format('Y-m-d').'.csv');
    }

    public function test_the_csv_has_input_advice_and_feedback_and_neutralises_formulas(): void
    {
        $application = $this->aanvraag();
        $advies = $this->advies($application, 'Het advies');
        $advies->feedbacks()->create(['user_id' => $this->user->id, 'body' => '=SOM(1+1)']);

        $stream = fopen('php://memory', 'w+');
        FeedbackExport::schrijf($stream, AdviceFeedback::query());
        rewind($stream);
        $csv = stream_get_contents($stream);

        $this->assertStringContainsString('feedback_id;datum;zaakcode', $csv);
        $this->assertStringContainsString('2026OV0001', $csv);
        $this->assertStringContainsString("'=SOM(1+1)", $csv);
        $this->assertStringContainsString('Het advies', $csv);
        $this->assertStringContainsString('Het betreft een dakkapel voor.', $csv);
        $this->assertStringContainsString('relevant_rules', $csv);
    }

    public function test_the_reconstruct_command_rebuilds_the_request_of_old_advices_with_feedback_and_marks_it(): void
    {
        $application = $this->aanvraag();
        $metFeedback = $this->advies($application, 'Oud advies', ['quickscan_request' => null, 'selected_rules' => json_encode(['bestemmingsvlakken' => ['w'], 'artikelen' => ['w|12.2.3 Toevoegingen aan het hoofdgebouw']])]);
        $metFeedback->feedbacks()->create(['user_id' => $this->user->id, 'body' => 'Oude feedback']);
        $zonderFeedback = $this->advies($application, 'Ander advies', ['quickscan_request' => null, 'selected_rules' => json_encode(['bestemmingsvlakken' => ['w'], 'artikelen' => ['w|12.2.3 Toevoegingen aan het hoofdgebouw']])]);
        $bewaard = $this->advies($application, 'Recent', ['quickscan_request' => ['model' => 'x']]);

        $this->artisan('advice:reconstruct-requests', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($metFeedback->fresh()->quickscan_request, 'dry-run slaat niets op');

        $this->artisan('advice:reconstruct-requests')->expectsOutputToContain('Gereconstrueerd: 1 van 1')->assertSuccessful();

        $aanvraag = $metFeedback->fresh()->quickscan_request;
        $this->assertArrayHasKey('_gereconstrueerd', $aanvraag);
        $this->assertStringContainsString('12.2.3 Toevoegingen aan het hoofdgebouw', $aanvraag['relevant_rules']);
        $this->assertSame(['model' => 'x'], $bewaard->fresh()->quickscan_request, 'een bewaarde aanvraag wordt nooit overschreven');
        $this->assertNull($zonderFeedback->fresh()->quickscan_request, 'zonder --all alleen adviezen met feedback');
        $this->assertSame($metFeedback->updated_at->timestamp, $metFeedback->fresh()->updated_at->timestamp, 'updated_at blijft onveranderd');
        $this->assertStringContainsString('Opnieuw opgebouwd', AdviesInvoer::samenvatting($metFeedback->fresh())['Let op']);

        $this->artisan('advice:reconstruct-requests', ['--all' => true])->assertSuccessful();
        $this->assertArrayHasKey('_gereconstrueerd', (array) $zonderFeedback->fresh()->quickscan_request);
    }
}
