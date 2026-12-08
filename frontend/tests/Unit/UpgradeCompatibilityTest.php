<?php

namespace Tests\Unit;

use App\Filament\Resources\ApplicationResource;
use App\Filament\Resources\UserResource;
use App\Models\Application;
use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class UpgradeCompatibilityTest extends TestCase
{
    public function test_named_routes_are_unique(): void
    {
        $routeNames = collect(Route::getRoutes())
            ->pluck('action.as')
            ->filter();

        $this->assertCount($routeNames->unique()->count(), $routeNames);
    }

    public function test_route_controllers_exist(): void
    {
        foreach (Route::getRoutes() as $route) {
            $controller = $route->getControllerClass();

            if ($controller !== null) {
                $this->assertTrue(class_exists($controller), "Missing route controller: {$controller}");
            }
        }
    }

    public function test_existing_shield_permission_names_remain_compatible(): void
    {
        $permissions = FilamentShield::getDefaultPermissionKeys(ApplicationResource::class, ['viewAny']);

        $this->assertSame('view_any_application', $permissions['viewAny']['key']);
    }

    public function test_filament_resource_schemas_build_on_the_upgraded_stack(): void
    {
        $applicationSchema = ApplicationResource::form(Schema::make()->model(Application::class));
        $userSchema = UserResource::form(Schema::make()->model(User::class));

        $this->assertNotEmpty($applicationSchema->getComponents(withHidden: true));
        $this->assertNotEmpty($userSchema->getComponents(withHidden: true));
    }

    public function test_filament_login_page_renders_on_the_upgraded_stack(): void
    {
        $this->withoutVite();

        $this->get('/login')
            ->assertOk()
            ->assertSee(config('branding.name'));
    }

    public function test_published_livewire_assets_match_the_installed_version(): void
    {
        $this->assertFileEquals(
            base_path('vendor/livewire/livewire/dist/manifest.json'),
            public_path('vendor/livewire/manifest.json'),
        );
    }
}
