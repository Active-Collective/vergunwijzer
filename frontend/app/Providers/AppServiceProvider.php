<?php

namespace App\Providers;

use App\Contracts\AanvraagKoppeling;
use App\Contracts\Zaaksysteem;
use App\Services\GeenAanvraagKoppeling;
use App\Services\GeenZaaksysteem;
use App\Support\Huisstijl;
use App\Support\InstellingRegels;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Pages\BasePage as Page;
use Filament\Resources\Resource;
use Filament\Widgets\Widget;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Standaard zonder externe koppelingen; implementaties registreren zichzelf via een eigen provider.
        $this->app->bind(Zaaksysteem::class, GeenZaaksysteem::class);
        $this->app->bind(AanvraagKoppeling::class, GeenAanvraagKoppeling::class);

        // Optionele provider met eigen koppelingen; ontbreekt in de publieke versie.
        if (class_exists(KoppelingenServiceProvider::class)) {
            $this->app->register(KoppelingenServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Instellingen die de frontend zelf bezit; die van de quickscan komen uit het schema van de quickscan.
        InstellingRegels::registreer('llm.model', [], 'Standaardmodel voor adviezen.', titel: 'Standaardmodel');
        InstellingRegels::registreer(
            Huisstijl::SLEUTEL, [],
            'Naam, kleuren en logo van de applicatie. Een leeg veld valt terug op de standaard uit de .env. Logo en favicon: een pad onder public/ (bijvoorbeeld /images/logo.svg) of een volledige URL.',
            ['type' => 'object', 'velden' => ['naam' => 'tekst', 'kleur_primair' => 'tekst', 'kleur_secundair' => 'tekst', 'logo' => 'tekst', 'favicon' => 'tekst']],
            'Huisstijl',
        );
        InstellingRegels::registreer('llm.modellen', [], 'Modellen die in de keuzelijst staan (JSON-lijst).', ['type' => 'lijst'], 'Beschikbare modellen');

        FilamentShield::buildPermissionKeyUsing(
            function (string $entity, string $affix, string $subject, string $case, string $separator): string {
                return match (true) {
                    is_subclass_of($entity, Resource::class) => Str::of($affix)
                        ->snake()
                        ->append('_')
                        ->append(
                            Str::of($entity)
                                ->afterLast('\\')
                                ->beforeLast('Resource')
                                ->replace('\\', '')
                                ->snake()
                                ->replace('_', '::')
                        )
                        ->toString(),
                    is_subclass_of($entity, Page::class) => Str::of('page_')
                        ->append(class_basename($entity))
                        ->toString(),
                    is_subclass_of($entity, Widget::class) => Str::of('widget_')
                        ->append(class_basename($entity))
                        ->toString(),
                };
            }
        );
    }
}
