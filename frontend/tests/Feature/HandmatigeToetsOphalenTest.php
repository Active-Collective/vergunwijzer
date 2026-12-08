<?php

namespace Tests\Feature;

use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Filament\Resources\ApplicationResource\Pages\ListApplication;
use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Models\User;
use App\Services\ApplicationRuleDataReviewService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class HandmatigeToetsOphalenTest extends TestCase
{
    use RefreshDatabase;

    private function aanvraag(?array $regeldata): Application
    {
        Event::fake();
        Queue::fake();
        Storage::fake('local');
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        ApplicationCategory::firstOrCreate(['name' => 'Vergunningsaanvraag']);
        $application = Application::create(['description' => 'test', 'status' => 'open', 'dso_number' => 123, 'application_category_id' => 1]);
        if ($regeldata !== null) {
            $application->forceFill(['rule_data_path' => "rule_data/{$application->id}.json"])->saveQuietly();
            Storage::disk('local')->put("rule_data/{$application->id}.json", json_encode($regeldata));
        }

        return $application;
    }

    private const ANALOOG_PLAN = ['requires_manual_check' => true, 'result_status' => 'complete', 'bestemmings_vlakken_results' => []];

    public function test_only_a_complete_but_analogue_plan_is_manual_by_design(): void
    {
        $service = app(ApplicationRuleDataReviewService::class);

        $this->assertTrue($service->isManualByDesign($this->aanvraag(self::ANALOOG_PLAN)));
        $this->assertFalse($service->isManualByDesign($this->aanvraag(['result_status' => 'partial_manual', 'requires_manual_check' => true])));
        $this->assertFalse($service->isManualByDesign($this->aanvraag(['result_status' => 'complete'])));
        $this->assertFalse($service->isManualByDesign($this->aanvraag(null)));
    }

    public function test_the_edit_page_hides_fetching_for_a_manual_check(): void
    {
        $application = $this->aanvraag(self::ANALOOG_PLAN);

        Livewire::test(EditApplication::class, ['record' => $application->getKey()])
            ->assertActionHidden('fetchDetails');
    }

    public function test_the_edit_page_still_offers_fetching_for_incomplete_data(): void
    {
        $application = $this->aanvraag(['result_status' => 'partial_manual', 'requires_manual_check' => true]);

        Livewire::test(EditApplication::class, ['record' => $application->getKey()])
            ->assertActionVisible('fetchDetails');
    }

    public function test_fetching_from_the_list_is_refused_for_a_manual_check(): void
    {
        $application = $this->aanvraag(self::ANALOOG_PLAN);

        Livewire::test(ListApplication::class)
            ->callTableAction('fetchDetails', $application)
            ->assertNotified('Handmatige toets');

        Queue::assertNothingPushed();
    }
}
