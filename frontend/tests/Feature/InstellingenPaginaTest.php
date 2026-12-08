<?php

namespace Tests\Feature;

use App\Filament\Pages\Instellingen;
use App\Models\AppSetting;
use App\Models\AppSettingVersion;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InstellingenPaginaTest extends TestCase
{
    use RefreshDatabase;

    private const TOETS = 'Toets {key}: {text}';

    private const SCHEMA = [
        ['key' => 'prompt.toets', 'groep' => 'prompt', 'type' => 'tekst', 'placeholders' => ['key', 'text'], 'vorm' => null,
            'omschrijving' => 'Toets van een aanvraag aan één artikel.', 'titel' => 'Toets per artikel', 'stappen' => ['3. Advies genereren'],
            'placeholder_uitleg' => ['key' => 'Sleutel van het artikel.', 'text' => 'Tekst van het artikel.']],
        ['key' => 'gemeente', 'groep' => 'gemeente', 'type' => 'json', 'placeholders' => null, 'omschrijving' => 'Gegevens van de gemeente (JSON).',
            'vorm' => ['type' => 'object', 'velden' => ['plannen' => 'lijst', 'hoofd' => 'tekst']]],
        ['key' => 'llm.parameters', 'groep' => 'llm', 'type' => 'json', 'placeholders' => null, 'omschrijving' => 'Parameters van het model.',
            'vorm' => ['type' => 'object', 'velden' => ['num_ctx' => 'getal', 'think' => 'ja_nee']]],
    ];

    /** @var array<string, mixed>|null Antwoord van de quickscan over het certificaat (standaard: nog 200 dagen geldig). */
    private ?array $certificaat = null;

    /** @var array<string, mixed>|null Antwoord van de quickscan over de berichtenbroker (standaard: verbonden, 1 consumer). */
    private ?array $mqStatus = null;

    /** Doet alsof de quickscan een waarde met "FOUT" erin afwijst. */
    private function quickscan(): void
    {
        Http::fake([
            '*/config/schema' => Http::response(['items' => self::SCHEMA]),
            '*/config/certificaat' => Http::response($this->certificaat ?? ['aanwezig' => true, 'geldig_tot' => now()->addDays(200)->toIso8601String(), 'dagen' => 200]),
            '*/config/mq/status' => Http::response($this->mqStatus ?? ['bereikbaar' => true, 'queue_bestaat' => true, 'consumers' => 1, 'berichten' => 0]),
            '*/config/validate' => fn ($request) => str_contains($request['value'], 'FOUT')
                ? Http::response(['error' => 'De placeholders kloppen niet.', 'ontbrekend' => ['text'], 'onbekend' => ['naam']], 422)
                : Http::response(['geldig' => true]),
        ]);
    }

    private function beheerder(bool $quickscan = true): User
    {
        $user = User::factory()->create(['name' => 'Beheerder Een']);
        Role::findOrCreate('super_admin', 'web');
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config()->set('services.quickscan.url', 'https://quickscan.example.test/api');
        Cache::flush();
        if ($quickscan) {
            $this->quickscan();
        }

        return $user;
    }

    public function test_it_warns_when_the_certificate_expires_soon(): void
    {
        $this->certificaat = ['aanwezig' => true, 'geldig_tot' => now()->addDays(10)->toIso8601String(), 'dagen' => 10];
        $this->beheerder();

        Livewire::test(Instellingen::class)->assertSeeHtml('data-testid="certificaat"')->assertSee('nog 10 dagen')->assertSee('Vervang het bestand');
    }

    public function test_it_shows_that_the_broker_has_a_consumer(): void
    {
        $this->mqStatus = ['bereikbaar' => true, 'queue_bestaat' => true, 'consumers' => 2, 'berichten' => 1];
        $this->beheerder();

        Livewire::test(Instellingen::class)
            ->assertSeeHtml('data-testid="mq-status"')
            ->assertSeeHtml('data-ok="ja"')
            ->assertSee('verbonden, 2 consumers op de queue, 1 bericht in de wachtrij');
    }

    public function test_it_warns_when_nothing_consumes_the_queue(): void
    {
        $this->mqStatus = ['bereikbaar' => true, 'queue_bestaat' => true, 'consumers' => 0, 'berichten' => 3];
        $this->beheerder();

        Livewire::test(Instellingen::class)->assertSeeHtml('data-ok="nee"')->assertSee('de queue heeft geen consumer')->assertSee('een advies mislukt');
    }

    public function test_it_warns_when_the_queue_does_not_exist(): void
    {
        $this->mqStatus = ['bereikbaar' => true, 'queue_bestaat' => false, 'consumers' => 0, 'berichten' => 0];
        $this->beheerder();

        Livewire::test(Instellingen::class)->assertSee('de queue bestaat niet');
    }

    public function test_it_shows_why_the_broker_is_unreachable(): void
    {
        $this->mqStatus = ['bereikbaar' => false, 'fout' => 'De broker is niet bereikbaar: controleer host, poort en of TLS aan of uit moet.'];
        $this->beheerder();

        Livewire::test(Instellingen::class)->assertSeeHtml('data-ok="nee"')->assertSee('De broker is niet bereikbaar');
    }

    public function test_the_saved_broker_setting_goes_to_the_status_check(): void
    {
        $mq = ['host' => 'broker.example.test', 'poort' => 5672, 'tls' => false, 'queue' => 'llm_queue', 'heartbeat' => 30];
        $this->beheerder();
        AppSetting::put('mq', json_encode($mq), 'scherm');
        Cache::flush();

        Livewire::test(Instellingen::class)->assertSeeHtml('data-testid="mq-status"');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/config/mq/status') && $request->data() === $mq);
    }

    public function test_the_broker_line_stays_away_when_the_quickscan_is_unreachable(): void
    {
        $this->beheerder(false);
        Http::fake(['*' => Http::response('kapot', 500)]);

        Livewire::test(Instellingen::class)->assertDontSeeHtml('data-testid="mq-status"');
    }

    public function test_it_warns_when_the_certificate_is_missing(): void
    {
        $this->certificaat = ['aanwezig' => false];
        $this->beheerder();

        Livewire::test(Instellingen::class)->assertSee('ontbreekt of is onleesbaar');
    }

    public function test_it_shows_the_certificate_without_a_warning_when_it_is_valid_for_long(): void
    {
        $this->beheerder();

        Livewire::test(Instellingen::class)->assertSee('nog 200 dagen')->assertDontSee('Vervang het bestand');
    }

    public function test_discarding_puts_the_saved_text_back_and_clears_the_error(): void
    {
        $this->beheerder();
        AppSetting::put('prompt.toets', self::TOETS, 'seed');

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->set('waarde', 'Nieuw FOUT {key}')
            ->call('opslaan')
            ->assertSet('foutmelding', 'Niet opgeslagen. Ontbrekende placeholders: {text}. Onbekende placeholders: {naam}.')
            ->call('kies', 'prompt.toets')
            ->assertSet('waarde', self::TOETS)
            ->assertSet('foutmelding', '');
    }

    public function test_an_unset_key_with_a_fixed_shape_shows_its_fields_and_can_be_filled(): void
    {
        $this->beheerder();

        Livewire::test(Instellingen::class)
            ->call('kies', 'gemeente')
            ->assertSet('invoer', ['plannen' => '', 'hoofd' => ''])
            ->set('invoer.hoofd', 'abc')
            ->assertSet('waarde', json_encode(['plannen' => [], 'hoofd' => 'abc'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function test_an_uploaded_logo_is_stored_inside_the_setting_and_unsafe_svgs_are_refused(): void
    {
        $this->beheerder();

        $pagina = Livewire::test(Instellingen::class)
            ->call('kies', 'huisstijl')
            ->set('uploads.logo', \Illuminate\Http\UploadedFile::fake()->image('logo.png', 40, 40))
            ->assertSet('foutmelding', '');
        $this->assertStringStartsWith('data:image/png;base64,', $pagina->get('invoer')['logo']);
        $this->assertStringContainsString('data:image/png;base64,', $pagina->get('waarde'));

        $pagina->call('opslaan');
        $this->assertStringStartsWith('data:image/png;base64,', \App\Support\Huisstijl::waarden()['logo']);

        $slecht = \Illuminate\Http\UploadedFile::fake()->createWithContent('aanval.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $pagina->set('uploads.favicon', $slecht)->assertSet('foutmelding', 'Dit is geen veilige svg (geen scripts of gebeurtenissen toegestaan).');
        $this->assertSame('', $pagina->get('invoer')['favicon']);

        $pagina->call('verwijderAfbeelding', 'logo')->assertSet('invoer.logo', '');
    }

    public function test_a_user_without_super_admin_gets_403(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->get('/instellingen')->assertForbidden();
        $this->assertFalse(Instellingen::canAccess());
    }

    public function test_the_page_lists_the_keys_of_the_quickscan_and_the_frontend_with_their_state(): void
    {
        $this->beheerder();
        AppSetting::put('llm.model', 'model-a', 'seed');

        Livewire::test(Instellingen::class)
            ->assertSee('Toets per artikel')
            ->assertSee('prompt.toets')
            ->assertSee('Standaardmodel')
            ->assertSee('3. Advies genereren')
            ->assertSee('Algemeen')
            ->assertSee('gemeente')
            ->assertSee('llm.model')
            ->assertSee('llm.modellen')
            ->assertSee('niet ingesteld')
            ->call('kies', 'prompt.toets')
            ->assertSee('Toets van een aanvraag aan één artikel.');
    }

    public function test_the_list_can_be_filtered_on_title_key_and_description(): void
    {
        $this->beheerder();

        Livewire::test(Instellingen::class)
            ->set('zoek', 'toets per')
            ->assertSee('prompt.toets')
            ->assertDontSee('llm.parameters')
            ->set('zoek', 'bestaatniet')
            ->assertSee('Geen instellingen gevonden.');
    }

    public function test_a_key_that_is_not_set_yet_can_be_filled_for_the_first_time(): void
    {
        $this->beheerder();

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->assertSet('waarde', '')
            ->assertSee('Gebruikt in stap: 3. Advies genereren')
            ->assertSee('Sleutel van het artikel.')
            ->assertSee('vult de quickscan bij elke aanvraag in')
            ->set('waarde', self::TOETS)
            ->call('opslaan')
            ->assertSet('foutmelding', '');

        $this->assertSame(self::TOETS, AppSetting::lookup('prompt.toets'));
        $this->assertSame('scherm', AppSetting::versies('prompt.toets')->first()->bron);
    }

    public function test_unsaved_changes_and_placeholders_are_tracked_live(): void
    {
        $this->beheerder();
        AppSetting::put('prompt.toets', self::TOETS, 'seed');

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->assertSet('gewijzigd', false)
            ->assertDontSee('Niet-opgeslagen wijzigingen')
            ->set('waarde', 'Toets {key} {onzin}')
            ->assertSet('gewijzigd', true)
            ->assertSee('Niet-opgeslagen wijzigingen')
            ->assertSee('{onzin}')
            ->assertSee('Bestaat niet');
    }

    public function test_a_changed_setting_is_marked_and_a_version_can_be_compared(): void
    {
        $this->beheerder();
        AppSetting::put('prompt.toets', self::TOETS, 'seed');

        Livewire::test(Instellingen::class)->assertDontSee('aangepast');

        AppSetting::put('prompt.toets', self::TOETS."\nextra regel", 'scherm');
        $eerste = AppSetting::standaard('prompt.toets')->id;

        Livewire::test(Instellingen::class)
            ->assertSee('aangepast')
            ->call('kies', 'prompt.toets')
            ->assertDontSee('data-testid="verschil"', false)
            ->call('bekijk', $eerste)
            ->assertSee('data-testid="verschil"', false)
            ->assertSee('+ extra regel');
    }

    public function test_saving_is_checked_by_the_quickscan_and_creates_a_version_with_user_and_note(): void
    {
        $user = $this->beheerder();
        AppSetting::put('prompt.toets', self::TOETS, 'seed');

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->set('waarde', 'Nieuw {key} en {text}')
            ->set('notitie', 'duidelijker')
            ->call('opslaan')
            ->assertSet('waarde', 'Nieuw {key} en {text}')
            ->assertSet('notitie', '');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/config/validate') && $r['key'] === 'prompt.toets' && $r['value'] === 'Nieuw {key} en {text}');
        $versie = AppSetting::versies('prompt.toets')->first();
        $this->assertSame('scherm', $versie->bron);
        $this->assertSame($user->id, $versie->user_id);
        $this->assertSame('duidelijker', $versie->notitie);
        $this->assertSame('Nieuw {key} en {text}', AppSetting::lookup('prompt.toets'));
    }

    public function test_a_422_from_the_quickscan_is_shown_in_dutch_and_nothing_is_saved(): void
    {
        $this->beheerder();
        AppSetting::put('prompt.toets', self::TOETS, 'seed');

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->set('waarde', 'FOUT {key}')
            ->call('opslaan')
            ->assertSee('Niet opgeslagen.')
            ->assertSee('Ontbrekende placeholders: {text}.')
            ->assertSee('Onbekende placeholders: {naam}.');

        $this->assertSame(self::TOETS, AppSetting::lookup('prompt.toets'));
        $this->assertCount(1, AppSetting::versies('prompt.toets'));
    }

    public function test_saving_a_quickscan_key_is_refused_when_the_quickscan_cannot_check_it(): void
    {
        $this->beheerder(false);
        AppSetting::put('prompt.toets', self::TOETS, 'seed');
        Http::fake(['*/config/certificaat' => Http::response(['aanwezig' => true, 'dagen' => 200]), '*/config/mq/status' => Http::response(['bereikbaar' => true, 'queue_bestaat' => true, 'consumers' => 1, 'berichten' => 0]), '*/config/schema' => Http::response(['items' => self::SCHEMA]), '*/config/validate' => Http::response('kapot', 500)]);

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->set('waarde', 'Nieuw {key} {text}')
            ->call('opslaan')
            ->assertSee('Niet gelukt:');

        $this->assertSame(self::TOETS, AppSetting::lookup('prompt.toets'));
    }

    public function test_the_page_still_works_when_the_quickscan_is_unreachable_for_the_frontend_keys(): void
    {
        $this->beheerder(false);
        AppSetting::put('llm.model', 'model-a', 'seed');
        Http::fake(['*' => Http::response('kapot', 500)]);

        Livewire::test(Instellingen::class)
            ->assertSee('De quickscan is nu niet bereikbaar')
            ->assertSee('llm.model')
            ->call('kies', 'llm.model')
            ->set('waarde', 'model-b')
            ->call('opslaan');

        $this->assertSame('model-b', AppSetting::lookup('llm.model'));
    }

    public function test_the_keys_of_the_frontend_are_checked_locally(): void
    {
        $this->beheerder();

        Livewire::test(Instellingen::class)
            ->call('kies', 'llm.modellen')
            ->set('waarde', '[]')
            ->call('opslaan')
            ->assertSee('Niet opgeslagen.');
        $this->assertFalse(AppSetting::bestaat('llm.modellen'));

        Livewire::test(Instellingen::class)
            ->call('kies', 'llm.modellen')
            ->set('invoer.items', "a:1\n\nb:2\n")
            ->call('opslaan');
        $this->assertSame(['a:1', 'b:2'], json_decode(AppSetting::lookup('llm.modellen'), true));
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/config/validate'));
    }

    public function test_restoring_a_version_and_back_to_default(): void
    {
        $this->beheerder();
        AppSetting::put('prompt.toets', self::TOETS, 'seed');
        AppSetting::put('prompt.toets', 'Anders {key} {text}', 'scherm');
        $eerste = AppSetting::standaard('prompt.toets')->id;

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->call('terugzetten', $eerste)
            ->assertSet('waarde', self::TOETS);
        $this->assertSame('herstel', AppSetting::versies('prompt.toets')->first()->bron);

        AppSetting::put('prompt.toets', 'Weer anders {key} {text}', 'scherm');
        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->call('terugNaarStandaard')
            ->assertSet('waarde', self::TOETS);
    }

    public function test_a_restored_version_the_quickscan_now_refuses_is_not_saved(): void
    {
        $this->beheerder();
        AppSetting::put('prompt.toets', 'FOUT {key}', 'seed');
        AppSetting::put('prompt.toets', self::TOETS, 'scherm');
        $oud = AppSetting::standaard('prompt.toets')->id;

        Livewire::test(Instellingen::class)
            ->call('kies', 'prompt.toets')
            ->call('terugzetten', $oud)
            ->assertSee('Niet opgeslagen.');

        $this->assertSame(self::TOETS, AppSetting::lookup('prompt.toets'));
        $this->assertSame(2, AppSettingVersion::query()->where('key', 'prompt.toets')->count());
    }

    public function test_a_json_key_with_a_fixed_shape_is_edited_per_field(): void
    {
        $this->beheerder();
        AppSetting::put('gemeente', json_encode(['plannen' => ['a', 'b'], 'hoofd' => 'x', 'extra' => 1]), 'seed');

        $page = Livewire::test(Instellingen::class)
            ->call('kies', 'gemeente')
            ->assertSet('invoer', ['plannen' => "a\nb", 'hoofd' => 'x'])
            ->set('invoer.plannen', "a\n\n c \n")
            ->set('invoer.hoofd', ' y ');

        $this->assertSame(['plannen' => ['a', 'c'], 'hoofd' => 'y', 'extra' => 1], json_decode($page->get('waarde'), true));

        $page->call('opslaan');
        $this->assertSame(['plannen' => ['a', 'c'], 'hoofd' => 'y', 'extra' => 1], json_decode(AppSetting::lookup('gemeente'), true));
    }

    public function test_numbers_and_switches_are_edited_with_their_own_input(): void
    {
        $this->beheerder();
        AppSetting::put('llm.parameters', json_encode(['num_ctx' => 4096, 'think' => false]), 'seed');

        $page = Livewire::test(Instellingen::class)
            ->call('kies', 'llm.parameters')
            ->assertSet('invoer', ['num_ctx' => '4096', 'think' => false])
            ->assertSeeHtml('type="number"')
            ->set('invoer.num_ctx', ' 8192 ')
            ->set('invoer.think', true);

        $this->assertSame(['num_ctx' => 8192, 'think' => true], json_decode($page->get('waarde'), true));
    }
}
