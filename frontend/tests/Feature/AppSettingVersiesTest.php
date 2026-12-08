<?php

namespace Tests\Feature;

use App\Exceptions\InstellingOngeldig;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\InstellingRegels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppSettingVersiesTest extends TestCase
{
    use RefreshDatabase;

    private const FILTER = 'Beoordeel {artikel_naam}: {regel_tekst} bij {aanvraag_details}';

    protected function setUp(): void
    {
        parent::setUp();
        InstellingRegels::registreer('prompt.filter', ['artikel_naam', 'regel_tekst', 'aanvraag_details'], 'Bepaalt of een regel van het plan van toepassing is.');
    }

    public function test_put_writes_value_and_version_and_clears_the_cache(): void
    {
        AppSetting::put('llm.model_x', 'een', 'seed');
        $this->assertSame('een', AppSetting::lookup('llm.model_x'));

        $user = User::factory()->create();
        AppSetting::put('llm.model_x', 'twee', 'scherm', $user, 'nieuwe waarde');

        $this->assertSame('twee', AppSetting::lookup('llm.model_x'));
        $versies = AppSetting::versies('llm.model_x');
        $this->assertCount(2, $versies);
        $this->assertSame('twee', $versies[0]->value);
        $this->assertSame('scherm', $versies[0]->bron);
        $this->assertSame($user->id, $versies[0]->user_id);
        $this->assertSame('nieuwe waarde', $versies[0]->notitie);
    }

    public function test_a_prompt_must_keep_exactly_its_placeholders(): void
    {
        try {
            AppSetting::put('prompt.filter', 'Alleen {artikel_naam} en {iets_anders}');
            $this->fail('verwacht een uitzondering');
        } catch (InstellingOngeldig $e) {
            $this->assertSame(['regel_tekst', 'aanvraag_details'], $e->ontbrekend);
            $this->assertSame(['iets_anders'], $e->onbekend);
        }
        $this->assertFalse(AppSetting::bestaat('prompt.filter'));
        $this->assertCount(0, AppSetting::versies('prompt.filter'));

        AppSetting::put('prompt.filter', self::FILTER);
        $this->assertTrue(AppSetting::bestaat('prompt.filter'));
    }

    public function test_json_braces_in_a_prompt_are_not_placeholders(): void
    {
        AppSetting::put('prompt.filter', self::FILTER."\n{\n \"relevant\": true\n}");
        $this->assertCount(1, AppSetting::versies('prompt.filter'));
    }

    public function test_plain_text_keys_do_not_accept_placeholders(): void
    {
        InstellingRegels::registreer('tekst.eenvoudig');
        $this->expectException(InstellingOngeldig::class);
        AppSetting::put('tekst.eenvoudig', 'tekst met {iets}');
    }

    public function test_restore_writes_a_new_version_with_the_old_value(): void
    {
        AppSetting::put('llm.model_x', 'een', 'seed');
        AppSetting::put('llm.model_x', 'twee');
        $eerste = AppSetting::versies('llm.model_x')->last();

        AppSetting::restore('llm.model_x', $eerste->id);

        $this->assertSame('een', AppSetting::lookup('llm.model_x'));
        $nieuwste = AppSetting::versies('llm.model_x')->first();
        $this->assertSame('herstel', $nieuwste->bron);
        $this->assertCount(3, AppSetting::versies('llm.model_x'));
    }

    public function test_restore_refuses_a_version_of_another_key(): void
    {
        AppSetting::put('llm.a', 'een', 'seed');
        AppSetting::put('llm.b', 'twee', 'seed');
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        AppSetting::restore('llm.a', AppSetting::versies('llm.b')->first()->id);
    }

    public function test_standaard_is_the_first_seed_version(): void
    {
        AppSetting::put('llm.model_x', 'een', 'seed');
        AppSetting::put('llm.model_x', 'twee');
        AppSetting::put('llm.model_x', 'drie', 'seed');

        $this->assertSame('een', AppSetting::standaard('llm.model_x')->value);
        $this->assertNull(AppSetting::standaard('llm.onbekend'));
    }

    public function test_the_migration_gives_existing_settings_a_seed_version(): void
    {
        \Illuminate\Support\Facades\Schema::drop('app_setting_versions');
        AppSetting::query()->create(['key' => 'llm.oud', 'value' => 'bestaand']);

        (require database_path('migrations/2026_11_02_120000_create_app_setting_versions_table.php'))->up();

        $versies = AppSetting::versies('llm.oud');
        $this->assertCount(1, $versies);
        $this->assertSame('seed', $versies[0]->bron);
        $this->assertSame('bestaand', AppSetting::standaard('llm.oud')->value);
    }
}
