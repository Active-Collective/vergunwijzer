<?php

namespace Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Json;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

class LivewireAuthorizationSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Gate::policy(SecurityFixtureRecord::class, SecurityFixturePolicy::class);
        Gate::define('security-fixture-json', fn (Authenticatable $user, int $recordId): bool => (int) $user->getAuthIdentifier() === $recordId);
        SecurityFixtureComponent::$touched = [];
        $this->actingAs((new User)->forceFill(['id' => 1]));
    }

    public function test_ordered_model_parameters_allow_only_the_authorized_record(): void
    {
        Livewire::test(SecurityFixtureComponent::class)
            ->call('touchRecord', 1)
            ->assertOk()
            ->call('touchRecord', 2)
            ->assertForbidden();

        $this->assertSame([1], SecurityFixtureComponent::$touched);
    }

    public function test_named_parameters_preserve_model_authorization(): void
    {
        Livewire::test(SecurityFixtureComponent::class)
            ->update(calls: [['method' => 'touchRecord', 'params' => ['record' => 2], 'path' => '']])
            ->assertForbidden();

        $this->assertSame([], SecurityFixtureComponent::$touched);
    }

    public function test_reordered_integer_keys_cannot_authorize_a_different_record(): void
    {
        Livewire::test(SecurityFixtureComponent::class)
            ->update(calls: [['method' => 'touchRecord', 'params' => [1 => 2, 0 => 1], 'path' => '']])
            ->assertNotFound();

        $this->assertSame([], SecurityFixtureComponent::$touched);
    }

    public function test_mixed_parameter_keys_are_rejected_without_execution(): void
    {
        Livewire::test(SecurityFixtureComponent::class)
            ->update(calls: [['method' => 'touchRecord', 'params' => [0 => 1, 'record' => 2], 'path' => '']])
            ->assertNotFound();

        $this->assertSame([], SecurityFixtureComponent::$touched);
    }

    public function test_reordered_event_parameters_are_rejected_without_execution(): void
    {
        Livewire::test(SecurityFixtureComponent::class)
            ->update(calls: [['method' => '__dispatch', 'params' => ['security-fixture', [1 => 2, 0 => 1]], 'path' => '']])
            ->assertNotFound();

        $this->assertSame([], SecurityFixtureComponent::$touched);
    }

    public function test_json_authorization_runs_before_the_method_body(): void
    {
        Livewire::test(SecurityFixtureComponent::class)
            ->update(calls: [['method' => 'jsonTouchRecord', 'params' => [], 'path' => '']])
            ->assertForbidden();

        $this->assertSame([], SecurityFixtureComponent::$touched);
    }

    public function test_authorized_json_method_still_runs(): void
    {
        Livewire::test(SecurityFixtureComponent::class)
            ->set('recordId', 1)
            ->update(calls: [['method' => 'jsonTouchRecord', 'params' => [], 'path' => '']])
            ->assertOk();

        $this->assertSame([1], SecurityFixtureComponent::$touched);
    }
}

class SecurityFixtureRecord extends Model
{
    protected $guarded = [];

    public function resolveRouteBinding($value, $field = null): ?self
    {
        return in_array((int) $value, [1, 2], true)
            ? new self(['id' => (int) $value, 'owner_id' => (int) $value])
            : null;
    }
}

class SecurityFixturePolicy
{
    public function update(Authenticatable $user, SecurityFixtureRecord $record): bool
    {
        return (int) $user->getAuthIdentifier() === (int) $record->owner_id;
    }
}

class SecurityFixtureComponent extends Component
{
    public static array $touched = [];

    public int $recordId = 2;

    #[On('security-fixture')]
    #[Authorize('update', 'record')]
    public function touchRecord(SecurityFixtureRecord $record): void
    {
        static::$touched[] = (int) $record->id;
    }

    #[Json]
    #[Authorize('security-fixture-json', 'recordId')]
    public function jsonTouchRecord(): array
    {
        static::$touched[] = $this->recordId;

        return ['accepted' => true];
    }

    public function render(): string
    {
        return '<div>synthetic security fixture</div>';
    }
}
