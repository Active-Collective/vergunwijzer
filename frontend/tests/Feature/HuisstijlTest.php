<?php

namespace Tests\Feature;

use App\Exceptions\InstellingOngeldig;
use App\Models\AppSetting;
use App\Support\Huisstijl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HuisstijlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_it_falls_back_to_the_env_defaults_without_a_setting(): void
    {
        $this->assertSame(config('branding.name'), Huisstijl::waarden()['naam']);
        $this->assertSame(config('branding.logo'), Huisstijl::waarden()['logo']);
    }

    public function test_the_setting_wins_and_empty_fields_keep_the_default(): void
    {
        AppSetting::put('huisstijl', json_encode(['naam' => 'Gemeente Voorbeeld', 'kleur_primair' => '#0f766e', 'kleur_secundair' => '', 'logo' => '', 'favicon' => '']), 'seed');

        $waarden = Huisstijl::waarden();

        $this->assertSame('Gemeente Voorbeeld', $waarden['naam']);
        $this->assertSame('#0f766e', $waarden['kleur_primair']);
        $this->assertSame(config('branding.secondary_color'), $waarden['kleur_secundair']);
        $this->assertSame(config('branding.logo'), $waarden['logo']);
    }

    public function test_the_panel_uses_the_setting_for_name_and_logo(): void
    {
        AppSetting::put('huisstijl', json_encode(['naam' => 'Gemeente Voorbeeld', 'kleur_primair' => '#0f766e', 'kleur_secundair' => '#b45309', 'logo' => '/images/eigen.svg', 'favicon' => '']), 'seed');

        $paneel = (new \App\Providers\Filament\AdminPanelProvider($this->app))->panel(\Filament\Panel::make());

        $this->assertSame('Gemeente Voorbeeld', $paneel->getBrandName());
        $this->assertStringEndsWith('/images/eigen.svg', (string) $paneel->getBrandLogo());
    }

    public function test_a_data_uri_logo_is_used_as_is_and_a_path_goes_through_asset(): void
    {
        $this->assertSame('data:image/png;base64,AAAA', Huisstijl::url('data:image/png;base64,AAAA'));
        $this->assertStringEndsWith('/images/logo.svg', Huisstijl::url('/images/logo.svg'));
    }

    public function test_a_logo_must_be_a_path_a_url_or_an_embedded_image(): void
    {
        $this->expectException(InstellingOngeldig::class);
        AppSetting::put('huisstijl', json_encode(['logo' => 'javascript:alert(1)']), 'scherm');
    }

    public function test_bad_colours_and_equal_colours_are_refused(): void
    {
        foreach ([['kleur_primair' => 'blauw'], ['kleur_primair' => '#123', 'kleur_secundair' => '#abcdef'], ['kleur_primair' => '#112233', 'kleur_secundair' => '#112233']] as $data) {
            try {
                AppSetting::put('huisstijl', json_encode($data), 'scherm');
                $this->fail('Had geweigerd moeten worden: '.json_encode($data));
            } catch (InstellingOngeldig) {
                $this->assertFalse(AppSetting::bestaat('huisstijl'));
            }
        }
    }
}
