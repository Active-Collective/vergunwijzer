<?php

namespace Tests\Feature;

use App\Jobs\FetchApplicationDetailsJob;
use App\Jobs\FetchApplicationRuleDataJob;
use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Services\ApplicationRuleDataRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HistoricalRuleDataRecoverySchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        Queue::fake();
        Storage::fake('local');
    }

    public function test_retry_wait_is_not_dispatched_before_its_due_time(): void
    {
        $application = $this->application([
            'rule_data_recovery_status' => ApplicationRuleDataRecoveryService::RETRY_WAIT,
            'rule_data_retry_at' => now()->addHour(),
        ]);
        Storage::disk('local')->put($this->detailsPath($application), '<xml />');

        $this->artisan('applications:check-files', ['--limit' => 1])
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_zero_byte_details_dispatch_a_single_details_recovery_job(): void
    {
        $application = $this->application();
        Storage::disk('local')->put($this->detailsPath($application), '');

        $this->artisan('applications:check-files', ['--limit' => 1])
            ->assertSuccessful();

        Queue::assertPushed(FetchApplicationDetailsJob::class, 1);
        Queue::assertNotPushed(FetchApplicationRuleDataJob::class);
    }

    public function test_granted_application_is_recovered_like_any_other(): void
    {
        $this->assertRecovered('verleend');
    }

    public function test_withdrawn_application_is_tried_and_the_source_decides(): void
    {
        $this->assertRecovered('Ingetrokken');
    }

    private function assertRecovered(string $status): void
    {
        $application = $this->application(['status' => $status]);

        $this->artisan('applications:check-files', ['--limit' => 1])
            ->assertSuccessful();

        Queue::assertPushed(FetchApplicationDetailsJob::class, 1);
        $this->assertSame(ApplicationRuleDataRecoveryService::PENDING, $application->refresh()->rule_data_recovery_status);
    }

    public function test_an_application_the_source_reported_gone_is_not_retried(): void
    {
        $this->application([
            'status' => 'ingetrokken (aanvrager)',
            'rule_data_recovery_status' => ApplicationRuleDataRecoveryService::NOT_APPLICABLE,
            'rule_data_last_error_code' => 'source_not_found',
        ]);

        $this->artisan('applications:check-files', ['--limit' => 5])
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_application_without_a_dso_number_is_excluded_by_the_query_itself(): void
    {
        $application = $this->application(['dso_number' => null]);

        $this->artisan('applications:check-files', ['--limit' => 1])
            ->assertSuccessful();

        Queue::assertNothingPushed();
        // Zonder dso_number is er niets op te vragen bij DSO/QuickScan; de query sluit
        // deze rij daarom al uit, net als bij een ingetrokken aanvraag.
        $this->assertNull($application->refresh()->rule_data_recovery_status);
    }

    public function test_incomplete_rule_data_is_retried_once_a_day_and_complete_data_is_left_alone(): void
    {
        $onvolledig = $this->application(['rule_data_path' => 'rule_data/x.json', 'rule_data_recovery_status' => ApplicationRuleDataRecoveryService::MANUAL_REVIEW]);
        $legacy = $this->application(['rule_data_path' => 'rule_data/y.json', 'rule_data_recovery_status' => ApplicationRuleDataRecoveryService::MANUAL_REVIEW]);
        $oud = $this->application(['rule_data_path' => 'rule_data/z.json', 'rule_data_recovery_status' => ApplicationRuleDataRecoveryService::MANUAL_REVIEW, 'created_at' => now()->subDays(30)]);
        foreach ([$onvolledig, $legacy, $oud] as $application) {
            Storage::disk('local')->put($this->detailsPath($application), '<xml />');
        }
        Storage::disk('local')->put('rule_data/x.json', json_encode(['result_status' => 'partial_manual', 'requires_manual_check' => true]));
        // Niet-gedigitaliseerd plan: handmatig, maar niet door ontbrekende data.
        Storage::disk('local')->put('rule_data/y.json', json_encode(['requires_manual_check' => true, 'result_status' => 'complete']));
        Storage::disk('local')->put('rule_data/z.json', json_encode(['result_status' => 'partial_manual']));

        $this->artisan('applications:check-files', ['--limit' => 5])->assertSuccessful();
        Queue::assertPushed(FetchApplicationRuleDataJob::class, 1);

        // Dezelfde dag niet nog eens.
        $this->artisan('applications:check-files', ['--limit' => 5])->assertSuccessful();
        Queue::assertPushed(FetchApplicationRuleDataJob::class, 1);
    }

    private function application(array $attributes = []): Application
    {
        $category = ApplicationCategory::create(['name' => 'Vergunning']);

        $application = Application::create([
            'application_category_id' => $category->id,
            'description' => 'Historische testaanvraag',
            'status' => 'open',
            'dso_number' => 123456789,
        ]);
        $application->forceFill(array_merge($attributes, [
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]))->saveQuietly();

        return $application;
    }

    private function detailsPath(Application $application): string
    {
        return "aanvragen/application_details_{$application->id}.xml";
    }
}
