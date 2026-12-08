<?php

namespace Tests\Feature;

use App\Enums\Bouwactiviteit;
use App\Filament\Resources\ApplicationResource\FormHelpers;
use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Jobs\VoorselecteerArtikelen;
use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Models\User;
use App\Services\ExternalApiService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ArtikelSelectieFormTest extends TestCase
{
    use RefreshDatabase;

    private function application(): Application
    {
        Event::fake();
        Storage::fake('local');
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        ApplicationCategory::create(['name' => 'Vergunningsaanvraag']);
        $application = Application::create(['description' => 'test', 'status' => 'open', 'application_category_id' => 1]);
        $application->forceFill(['application_details' => json_encode(['vx_toelichtingVerzoek' => 'Achterzijde.', 'vx_project' => ['vx_omschrijving' => 'Het plaatsen van een dakkapel']])])->saveQuietly();
        $application->forceFill(['rule_data_path' => "rule_data/{$application->id}.json"])->saveQuietly();
        Storage::disk('local')->put("rule_data/{$application->id}.json", json_encode([
            'bestemmings_vlakken_results' => [['id' => 'w', 'naam' => 'Wonen (enkelbestemming)', 'type' => 'enkelbestemming', 'teksten' => [[
                '12.1 Bestemmingsomschrijving' => 'x',
                '12.2.2 Hoofdgebouwen' => 'y',
                '12.2.3 Toevoegingen aan het hoofdgebouw' => 'z',
                '12.2.5 Overige bebouwing' => 'q',
            ]]]],
        ]));

        return $application;
    }

    private function mockVoorstel(): void
    {
        $api = \Mockery::mock(ExternalApiService::class);
        $api->shouldReceive('proposeArticles')
            ->once()
            ->withArgs(fn ($artikelen, $toelichting, $omschrijving) => array_column($artikelen, 'sleutel') === [
                'w|12.1 Bestemmingsomschrijving', 'w|12.2.2 Hoofdgebouwen', 'w|12.2.3 Toevoegingen aan het hoofdgebouw', 'w|12.2.5 Overige bebouwing',
            ] && $omschrijving === 'Het plaatsen van een dakkapel' && $toelichting === 'Achterzijde.')
            ->andReturn([
                'w|12.2.3 Toevoegingen aan het hoofdgebouw' => ['voorstel' => true, 'reden' => 'Een dakkapel is een toevoeging.'],
                'w|12.1 Bestemmingsomschrijving' => ['voorstel' => false, 'reden' => 'Geen bouwregels.'],
                'w|12.2.2 Hoofdgebouwen' => ['voorstel' => false, 'reden' => 'Geen uitbreiding van de woning.'],
                'w|12.2.5 Overige bebouwing' => ['voorstel' => false, 'reden' => 'Geen bijgebouw.'],
            ]);
        $this->app->instance(ExternalApiService::class, $api);
    }

    public function test_preselection_at_intake_is_shown_without_asking_the_ai_again(): void
    {
        $application = $this->application();
        $this->mockVoorstel();

        // Bij binnenkomst, alleen op basis van de aanvraag.
        (new VoorselecteerArtikelen($application->id))->handle();

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->assertSet('data.rules.artikelen', ['w|12.2.3 Toevoegingen aan het hoofdgebouw'])
            // De standaardkeuze volgt de activiteit: bij een wijziging worden de artikelen opnieuw gezet.
            ->set('data.activity', 'aan_en_uitbouw')
            ->assertSet('data.rules.artikelen', [])
            // Voorstel is compleet: geen tweede AI-aanroep (mock verwacht er één).
            ->call('voorstelArtikelen', true)
            ->assertSet('data.rules.artikelen', ['w|12.2.5 Overige bebouwing'])
            ->mountAction(TestAction::make('geselecteerdeArtikelen')->schemaComponent('rules.artikelen'))
            ->assertMountedActionModalSee(['Een dakkapel is een toevoeging.', 'Geen bouwregels.', 'Geen uitbreiding van de woning.', 'Geen bijgebouw.']);
    }

    public function test_the_articles_are_shown_grouped_per_zone_with_the_chosen_ones_open(): void
    {
        $application = $this->application();
        $this->mockVoorstel();
        (new VoorselecteerArtikelen($application->id))->handle();

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->assertSeeHtml('ak-groep')
            ->assertSee('1 gekozen')
            ->assertSee('12.2.3 Toevoegingen aan het hoofdgebouw')
            ->assertSee('overige artikelen')
            ->mountAction(TestAction::make('artikelTekst')->schemaComponent('rules.artikelen')->arguments(['sleutel' => 'w|12.2.3 Toevoegingen aan het hoofdgebouw', 'titel' => '12.2.3 Toevoegingen aan het hoofdgebouw']))
            ->assertMountedActionModalSee('12.2.3 Toevoegingen aan het hoofdgebouw');
    }

    public function test_the_documents_for_this_location_link_to_their_rules_when_known(): void
    {
        $application = $this->application();
        Storage::disk('local')->put($application->rule_data_path, json_encode([
            'regelteksten_documenten' => ['Omgevingswet', 'Haven Noord - Kade'],
            'regelteksten_documenten_links' => ['Omgevingswet' => 'https://dso.example/ow'],
        ]));

        $opties = FormHelpers::getOmgevingsplanOptions($application);

        $this->assertSame(['https://dso.example/ow'], $opties['Omgevingswet']['tekst_urls']);
        $this->assertSame([], $opties['Haven Noord - Kade']['tekst_urls']);
    }

    public function test_preselection_waits_until_all_rules_are_in(): void
    {
        $application = $this->application();
        $path = $application->rule_data_path;
        $regels = json_decode(Storage::disk('local')->get($path), true);
        Storage::disk('local')->put($path, json_encode($regels + ['requires_manual_check' => true, 'result_status' => 'partial_manual']));

        // Gedeeltelijke regeldata: de AI wordt niet gevraagd, ook niet bij het openen van het formulier.
        $api = \Mockery::mock(ExternalApiService::class);
        $api->shouldNotReceive('proposeArticles');
        $this->app->instance(ExternalApiService::class, $api);

        (new VoorselecteerArtikelen($application->id))->handle();
        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])->call('voorstelArtikelen');

        $this->assertNull($application->fresh()->artikel_voorstel);

        // Zodra de regels compleet zijn, wordt er wel voorgesteld.
        Storage::disk('local')->put($path, json_encode($regels + ['result_status' => 'complete']));
        $this->mockVoorstel();
        (new VoorselecteerArtikelen($application->id))->handle();

        $this->assertNotNull($application->fresh()->artikel_voorstel);
    }

    /** Een tijdelijke publieke map; met `$bestanden` staan de plan-pdf's erin, zonder is hij leeg. */
    private function publiekeMap(bool $bestanden): void
    {
        $map = sys_get_temp_dir().'/publiek-'.uniqid();
        mkdir($map.'/downloads', 0777, true);
        if ($bestanden) {
            foreach (['plankaart.pdf', 'Toelichting.pdf', 'voorschriften.pdf'] as $pdf) {
                file_put_contents("{$map}/downloads/{$pdf}", '%PDF-1.4');
            }
        }
        $this->app->usePublicPath($map);
    }

    public function test_the_plan_downloads_list_only_the_files_that_exist(): void
    {
        $this->publiekeMap(false);
        $this->assertSame([], FormHelpers::analoogPlanBestanden());

        $this->publiekeMap(true);
        $this->assertSame(['Plankaart', 'Toelichting', 'Voorschriften (regels)'], array_column(FormHelpers::analoogPlanBestanden(), 'naam'));
    }

    public function test_a_manual_check_shows_the_notice_and_no_advice_inputs(): void
    {
        $this->publiekeMap(true);
        $application = $this->application();
        Storage::disk('local')->put($application->rule_data_path, json_encode([
            'requires_manual_check' => true,
            'manual_check_reasons' => ['legacy_plan_not_digitized'],
            'result_status' => 'complete',
        ]));

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->assertSee('Handmatige toets: plan niet digitaal beschikbaar')
            ->assertSee('Geen AI-advies mogelijk')
            ->assertSee('plankaart.pdf', false)
            ->assertDontSee('Toepasselijke regels')
            ->assertDontSee('Gegevens voor de toets')
            ->assertDontSee('Wat wordt er gebouwd?');
    }

    public function test_notifications_tell_the_user_what_happened_and_what_to_do(): void
    {
        $application = $this->application();

        // Advies klaar: melding voor het herladen.
        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->set('isGeneratingAdvice', true)
            ->call('pollAdviceStatus')
            ->assertNotified('Advies klaar');

        // Geen automatisch advies mogelijk: zegt wat er kan.
        Storage::disk('local')->put($application->rule_data_path, json_encode(['requires_manual_check' => true, 'manual_check_reasons' => ['legacy_plan_not_digitized']]));
        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->call('generateAdvice')
            ->assertNotified('Advies niet beschikbaar');
    }

    public function test_the_modal_says_when_an_article_was_chosen_against_the_ai_advice(): void
    {
        $application = $this->application();
        $this->mockVoorstel();
        (new VoorselecteerArtikelen($application->id))->handle();

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            // De AI koos alleen 12.2.3; de behandelaar vinkt 12.2.2 erbij aan.
            ->set('data.rules.artikelen', ['w|12.2.3 Toevoegingen aan het hoofdgebouw', 'w|12.2.2 Hoofdgebouwen'])
            ->mountAction(TestAction::make('geselecteerdeArtikelen')->schemaComponent('rules.artikelen'))
            ->assertMountedActionModalSee(['AI-toelichting', 'Handmatig gekozen · de AI stelde dit niet voor', 'Reden van de AI: Geen uitbreiding van de woning.', 'AI-toelichting · niet voorgesteld']);
    }

    public function test_the_model_choice_is_only_visible_for_a_super_admin(): void
    {
        $application = $this->application();

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->assertDontSeeHtml('AI-model');

        $user = User::factory()->create();
        Role::findOrCreate('super_admin', 'web');
        $user->assignRole('super_admin');
        $this->actingAs($user);

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->assertSeeHtml('AI-model');
    }

    public function test_building_type_follows_the_activity_and_the_choice_for_extensions(): void
    {
        $this->assertSame([false, true], Bouwactiviteit::bouwsoortVlaggen('dakkapel', null));
        $this->assertSame([true, false], Bouwactiviteit::bouwsoortVlaggen('dakopbouw', 'bijgebouw'));
        $this->assertSame([true, false], Bouwactiviteit::bouwsoortVlaggen('aan_en_uitbouw', 'hoofdgebouw'));
        $this->assertSame([false, false], Bouwactiviteit::bouwsoortVlaggen('aan_en_uitbouw', 'bijgebouw'));

        $application = $this->application();
        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->set('data.activity', 'aan_en_uitbouw')
            ->assertSeeHtml('Wat voor aan- of uitbouw?')
            ->set('data.activity', 'dakkapel')
            ->assertDontSeeHtml('Wat voor aan- of uitbouw?')
            ->assertDontSeeHtml('Goothoogte hoofdgebouw');
    }

    public function test_saving_stores_the_derived_building_type(): void
    {
        $application = $this->application();

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->set('data.activity', 'aan_en_uitbouw')
            ->set('data.bouwsoort', 'hoofdgebouw')
            ->call('save')
            ->assertHasNoErrors();

        $advies = $application->fresh()->lastAdvice;
        $this->assertSame([1, 0], [(int) $advies->is_main_building, (int) $advies->is_addition_main_building]);
    }

    public function test_page_only_polls_while_advice_is_being_generated(): void
    {
        $application = $this->application();

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->assertDontSeeHtml('wire:poll.3000ms')
            ->set('isGeneratingAdvice', true)
            ->assertSeeHtml('wire:poll.3000ms="pollAdviceStatus"');
    }

    public function test_missing_preselection_is_made_when_the_form_opens(): void
    {
        $application = $this->application();
        $this->mockVoorstel();

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->call('voorstelArtikelen')
            ->assertSet('data.rules.artikelen', ['w|12.2.3 Toevoegingen aan het hoofdgebouw']);

        $this->assertTrue($application->fresh()->artikel_voorstel['w|12.2.3 Toevoegingen aan het hoofdgebouw']['voorstel']);
    }

    public function test_the_article_list_follows_the_choice_of_building_type(): void
    {
        $application = $this->application();
        $this->mockVoorstel();
        (new VoorselecteerArtikelen($application->id))->handle();

        $test = Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])
            ->set('data.activity', 'aan_en_uitbouw')
            ->set('data.bouwsoort', 'bijgebouw')
            ->call('voorstelArtikelen', true)
            ->assertSet('data.rules.artikelen', ['w|12.2.5 Overige bebouwing']);

        // "Vergroting van het hoofdgebouw zelf" vinkt Hoofdgebouwen aan en Overige bebouwing uit.
        $test->set('data.bouwsoort', 'hoofdgebouw')
            ->assertSet('data.rules.artikelen', [])
            ->call('voorstelArtikelen', true)
            ->assertSet('data.rules.artikelen', ['w|12.2.2 Hoofdgebouwen']);

        // En weer terug.
        $test->set('data.bouwsoort', 'bijgebouw')
            ->call('voorstelArtikelen', true)
            ->assertSet('data.rules.artikelen', ['w|12.2.5 Overige bebouwing']);

        // Een dakopbouw is altijd een vergroting van het hoofdgebouw.
        $test->set('data.activity', 'dakopbouw')
            ->call('voorstelArtikelen', true)
            ->assertSet('data.rules.artikelen', ['w|12.2.2 Hoofdgebouwen']);
    }
}
