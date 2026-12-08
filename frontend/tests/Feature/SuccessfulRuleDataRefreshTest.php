<?php

namespace Tests\Feature;

use App\Contracts\Zaaksysteem;
use App\Jobs\FetchApplicationRuleDataJob;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\ExternalApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class SuccessfulRuleDataRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_refresh_archives_partial_data_and_unblocks_advice(): void
    {
        Event::fake();
        Storage::fake('local');
        $application = Application::create([
            'description' => 'Testaanvraag',
            'is_fetching_details' => true,
        ]);
        $path = "rule_data/{$application->id}.json";
        Storage::disk('local')->put($path, json_encode([
            'requires_manual_check' => true,
            'manual_check_reasons' => [
                ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE,
            ],
        ]));

        $healthyRuleData = [
            'requires_manual_check' => false,
            'manual_check_reasons' => [],
            'errors' => [],
            'address' => [
                'street' => 'Voorbeeldstraat',
                'house_number' => '1',
                'postal_code' => '1234AB',
                'city' => 'Voorbeeldstad',
            ],
        ];
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchApplicationRuleData')
            ->once()
            ->andReturn($healthyRuleData);

        $result = (new FetchApplicationRuleDataJob(
            $application,
            'aanvragen/application.xml',
        ))->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertTrue($result);
        $this->assertSame($healthyRuleData, json_decode(
            Storage::disk('local')->get($path),
            true,
        ));
        $this->assertCount(2, Storage::disk('local')->files('rule_data'));

        $application->refresh();
        $this->assertSame($path, $application->rule_data_path);
        $this->assertFalse((bool) $application->is_fetching_details);
        $this->assertSame(
            ApplicationRuleDataRecoveryService::COMPLETE,
            $application->rule_data_recovery_status,
        );
        $this->assertFalse(
            app(ApplicationRuleDataReviewService::class)
                ->resolve($application)
                ->requiresManualCheck,
        );
    }

    public function test_partial_refresh_does_not_overwrite_existing_complete_rule_data(): void
    {
        Event::fake();
        Storage::fake('local');
        $application = Application::create([
            'description' => 'Testaanvraag',
            'is_fetching_details' => true,
        ]);
        $path = "rule_data/{$application->id}.json";
        $completeRuleData = [
            'result_status' => 'complete',
            'advice_eligible' => true,
            'requires_manual_check' => false,
            'errors' => [],
        ];
        Storage::disk('local')->put($path, json_encode($completeRuleData));
        $application->update(['rule_data_path' => $path]);

        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchApplicationRuleData')
            ->once()
            ->andReturn([
                'result_status' => 'partial_manual',
                'advice_eligible' => false,
                'requires_manual_check' => true,
                'errors' => [['code' => 'request_budget_exhausted']],
            ]);

        $result = (new FetchApplicationRuleDataJob(
            $application,
            'aanvragen/application.xml',
            false,
        ))->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertTrue($result);
        $this->assertSame(
            $completeRuleData,
            json_decode(Storage::disk('local')->get($path), true),
        );
        $this->assertCount(1, Storage::disk('local')->files('rule_data'));
        $this->assertSame(
            ApplicationRuleDataRecoveryService::COMPLETE,
            $application->refresh()->rule_data_recovery_status,
        );
    }

    public function test_partial_result_is_stored_but_remains_blocked_for_advice(): void
    {
        Event::fake();
        Storage::fake('local');
        $application = Application::create([
            'description' => 'Testaanvraag',
            'is_fetching_details' => true,
        ]);
        $partialRuleData = [
            'result_status' => 'partial_manual',
            'advice_eligible' => false,
            'requires_manual_check' => true,
            'manual_check_reasons' => ['upstream_data_incomplete'],
            'errors' => [['code' => 'request_budget_exhausted']],
        ];
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchApplicationRuleData')
            ->once()
            ->andReturn($partialRuleData);

        $result = (new FetchApplicationRuleDataJob(
            $application,
            'aanvragen/application.xml',
            false,
        ))->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertTrue($result);
        $application->refresh();
        $this->assertSame(
            ApplicationRuleDataRecoveryService::MANUAL_REVIEW,
            $application->rule_data_recovery_status,
        );
        $this->assertTrue(
            app(ApplicationRuleDataReviewService::class)
                ->resolve($application)
                ->requiresManualCheck,
        );
    }
}
