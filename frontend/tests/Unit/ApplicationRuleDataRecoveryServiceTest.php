<?php

namespace Tests\Unit;

use App\Exceptions\QuickScanRequestFailed;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ApplicationRuleDataRecoveryServiceTest extends TestCase
{
    private ApplicationRuleDataRecoveryService $service;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-08-03 12:00:00');
        $this->service = app(ApplicationRuleDataRecoveryService::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_request_budget_gets_one_six_hour_retry_then_manual_review(): void
    {
        $application = (new Application)->forceFill(['id' => 123]);
        $failure = new QuickScanRequestFailed(
            123,
            503,
            'request_budget_exhausted',
            'rp_rules',
            true,
        );

        $this->assertTrue($this->service->recordFailure($application, $failure));
        $this->assertSame(
            ApplicationRuleDataRecoveryService::RETRY_WAIT,
            $application->rule_data_recovery_status,
        );
        $this->assertTrue(
            CarbonImmutable::parse($application->rule_data_retry_at)
                ->equalTo(CarbonImmutable::now()->addHours(6))
        );

        $this->assertTrue($this->service->recordFailure($application, $failure));
        $this->assertSame(
            ApplicationRuleDataRecoveryService::MANUAL_REVIEW,
            $application->rule_data_recovery_status,
        );
        $this->assertNull($application->rule_data_retry_at);
    }

    public function test_temporary_failures_use_bounded_backoff_and_then_stop(): void
    {
        $application = (new Application)->forceFill(['id' => 123]);
        $failure = new QuickScanRequestFailed(
            123,
            503,
            'upstream_error',
            'core_rules',
            true,
        );
        $expectedMinutes = [15, 60, 360, 1440];

        foreach ($expectedMinutes as $index => $minutes) {
            $shouldReport = $this->service->recordFailure($application, $failure);
            $this->assertSame(
                ApplicationRuleDataRecoveryService::RETRY_WAIT,
                $application->rule_data_recovery_status,
            );
            $this->assertTrue(
                CarbonImmutable::parse($application->rule_data_retry_at)
                    ->equalTo(CarbonImmutable::now()->addMinutes($minutes)),
                "Backoff attempt {$index} did not match",
            );
            // Een eerste, tijdelijke hapering wordt niet gemeld; een herhaling wel.
            $this->assertSame($index >= 1, $shouldReport);
        }

        $shouldReport = $this->service->recordFailure($application, $failure);

        $this->assertSame(
            ApplicationRuleDataRecoveryService::MANUAL_REVIEW,
            $application->rule_data_recovery_status,
        );
        $this->assertNull($application->rule_data_retry_at);
        $this->assertTrue($shouldReport);
    }

    public function test_source_not_found_is_not_retried(): void
    {
        $application = (new Application)->forceFill(['id' => 123]);
        $failure = new QuickScanRequestFailed(
            123,
            404,
            'source_not_found',
            'application_details',
            false,
        );

        $this->service->recordFailure($application, $failure);

        $this->assertSame(
            ApplicationRuleDataRecoveryService::MANUAL_REVIEW,
            $application->rule_data_recovery_status,
        );
        $this->assertNull($application->rule_data_retry_at);
    }

    public function test_a_404_for_a_withdrawn_application_is_not_applicable_and_not_reported(): void
    {
        foreach (['Ingetrokken', 'ingetrokken (aanvrager)', 'Afgebroken'] as $status) {
            $application = new Application(['status' => $status]);
            $failure = new QuickScanRequestFailed(1, 404, 'source_not_found', 'application_details', false);

            $this->assertTrue($this->service->isWithdrawn($application), $status);
            $this->assertFalse($this->service->recordFailure($application, $failure), "{$status} hoeft niet naar Sentry");
            $this->assertSame(ApplicationRuleDataRecoveryService::NOT_APPLICABLE, $application->rule_data_recovery_status);
            $this->assertNull($application->rule_data_retry_at);
            $this->assertTrue($this->service->isSourceGone($application));
        }
    }

    public function test_a_404_for_an_active_or_granted_application_still_needs_a_manual_review(): void
    {
        foreach (['open', 'in behandeling', 'Verleend', 'Verwerkt'] as $status) {
            $application = new Application(['status' => $status]);
            $failure = new QuickScanRequestFailed(1, 404, 'source_not_found', 'application_details', false);

            $this->assertFalse($this->service->isWithdrawn($application), $status);
            $this->assertTrue($this->service->recordFailure($application, $failure), "{$status} wordt gemeld");
            $this->assertSame(ApplicationRuleDataRecoveryService::MANUAL_REVIEW, $application->rule_data_recovery_status);
            $this->assertFalse($this->service->isSourceGone($application));
        }
    }

    public function test_a_temporary_failure_for_a_withdrawn_application_is_retried_like_any_other(): void
    {
        $application = new Application(['status' => 'Ingetrokken']);
        $failure = new QuickScanRequestFailed(1, 503, 'upstream_error', 'application_details', true);

        $this->service->recordFailure($application, $failure);

        $this->assertSame(ApplicationRuleDataRecoveryService::RETRY_WAIT, $application->rule_data_recovery_status);
    }
}
