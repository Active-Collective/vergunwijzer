<?php

namespace Tests\Feature;

use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Filament\Resources\ApplicationResource\Pages\ListApplication;
use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class IngetrokkenAanvragerMarkeringTest extends TestCase
{
    use RefreshDatabase;

    private function aanvraag(string $status): Application
    {
        Event::fake();
        Storage::fake('local');
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        ApplicationCategory::create(['name' => 'Vergunningsaanvraag']);
        $application = Application::create(['description' => 'test', 'status' => $status, 'application_category_id' => 1]);
        $application->forceFill(['rule_data_path' => "rule_data/{$application->id}.json"])->saveQuietly();
        Storage::disk('local')->put("rule_data/{$application->id}.json", json_encode(['bestemmings_vlakken_results' => []]));

        return $application;
    }

    public function test_only_the_applicant_status_counts_as_withdrawn_by_the_applicant(): void
    {
        $this->assertTrue((new Application(['status' => 'ingetrokken (aanvrager)']))->isWithdrawnByApplicant());
        $this->assertTrue((new Application(['status' => ' Ingetrokken (Aanvrager) ']))->isWithdrawnByApplicant());
        $this->assertFalse((new Application(['status' => 'ingetrokken']))->isWithdrawnByApplicant());
        $this->assertFalse((new Application(['status' => null]))->isWithdrawnByApplicant());
    }

    public function test_the_edit_page_marks_an_application_withdrawn_by_the_applicant(): void
    {
        $application = $this->aanvraag('ingetrokken (aanvrager)');

        Livewire::test(EditApplication::class, ['record' => $application->getKey()])
            ->assertSee('Ingetrokken door aanvrager')
            ->assertSee('De DSO geeft een door de aanvrager ingetrokken aanvraag meestal niet meer terug');
    }

    public function test_the_edit_page_does_not_mark_a_plain_withdrawn_application(): void
    {
        $application = $this->aanvraag('ingetrokken');

        Livewire::test(EditApplication::class, ['record' => $application->getKey()])
            ->assertDontSee('Ingetrokken door aanvrager');
    }

    public function test_the_list_shows_the_marking_for_the_applicant_status_only(): void
    {
        $this->aanvraag('ingetrokken (aanvrager)');
        Application::create(['description' => 'andere', 'status' => 'verleend', 'application_category_id' => 1]);

        Livewire::test(ListApplication::class)
            ->assertSee('Ingetrokken door aanvrager')
            ->assertSee('verleend');
    }
}
