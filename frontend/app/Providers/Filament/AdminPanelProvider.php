<?php

namespace App\Providers\Filament;

use App\Support\Huisstijl;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Joaopaulolndev\FilamentEditProfile\FilamentEditProfilePlugin;
use Joaopaulolndev\FilamentEditProfile\Pages\EditProfilePage;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $huisstijl = Huisstijl::waarden();

        return $panel
            ->default()
            ->login()
            ->id('admin')
            ->path('/')
            ->colors([
                'danger' => Color::Red,
                'gray' => Color::Slate,
                'info' => $huisstijl['kleur_primair'],
                'primary' => $huisstijl['kleur_primair'],
                'success' => Color::Emerald,
                'warning' => Color::Orange,
                'secondary' => $huisstijl['kleur_secundair'],
            ])
            ->brandLogo(Huisstijl::url($huisstijl['logo']))
            ->favicon(Huisstijl::url($huisstijl['favicon']))
            ->brandName($huisstijl['naam'])
            ->font('Open Sans')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->darkMode(false)
            ->sidebarCollapsibleOnDesktop()
            ->plugins([
                FilamentEditProfilePlugin::make()
                    ->slug('my-profile')
                    ->setTitle('Mijn Profiel')
                    ->setNavigationLabel('Mijn Profiel')
                    ->setIcon('heroicon-o-user')
                    ->setSort(10)
                    ->shouldShowAvatarForm(),
                FilamentShieldPlugin::make(),
            ])
            ->userMenuItems([
                'profile' => MenuItem::make()
                    ->label(fn () => auth()->user()->name)
                    ->url(fn (): string => EditProfilePage::getUrl())
                    ->icon('heroicon-m-user-circle'),
            ])
            ->viteTheme('resources/css/filament/admin/theme.css');
    }
}
