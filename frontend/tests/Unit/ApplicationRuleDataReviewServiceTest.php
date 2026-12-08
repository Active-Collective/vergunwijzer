<?php

namespace Tests\Unit;

use App\Models\Application;
use App\Services\ApplicationRuleDataReviewService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApplicationRuleDataReviewServiceTest extends TestCase
{
    private ApplicationRuleDataReviewService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->service = app(ApplicationRuleDataReviewService::class);
    }

    public function test_legacy_manual_check_without_reasons_remains_legacy_plan(): void
    {
        $application = $this->applicationWithRuleData([
            'requires_manual_check' => true,
            'errors' => [],
        ]);

        $status = $this->service->resolve($application);

        $this->assertTrue($status->requiresManualCheck);
        $this->assertSame(
            [ApplicationRuleDataReviewService::LEGACY_PLAN_NOT_DIGITIZED],
            $status->reasons,
        );
    }

    public function test_upstream_incomplete_data_requires_manual_review(): void
    {
        $errors = [[
            'service' => 'rp',
            'phase' => 'plan_metadata',
            'code' => 'upstream_route_unavailable',
        ]];
        $application = $this->applicationWithRuleData([
            'requires_manual_check' => true,
            'manual_check_reasons' => [
                ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE,
            ],
            'errors' => $errors,
        ]);

        $status = $this->service->resolve($application);

        $this->assertTrue($status->requiresManualCheck);
        $this->assertTrue($status->hasReason(
            ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE
        ));
        $this->assertSame($errors, $status->errors);
    }

    public function test_errors_from_older_quickscan_result_require_manual_review(): void
    {
        $errors = [[
            'service' => 'rp',
            'phase' => 'plan_metadata',
            'code' => 'upstream_route_unavailable',
        ]];
        $application = $this->applicationWithRuleData([
            'requires_manual_check' => false,
            'errors' => $errors,
        ]);

        $status = $this->service->resolve($application);

        $this->assertTrue($status->requiresManualCheck);
        $this->assertSame(
            [ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE],
            $status->reasons,
        );
        $this->assertSame($errors, $status->errors);
    }

    public function test_successful_refresh_removes_the_review_block(): void
    {
        $application = $this->applicationWithRuleData([
            'requires_manual_check' => true,
            'manual_check_reasons' => [
                ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE,
            ],
            'errors' => [['service' => 'rp']],
        ]);

        Storage::disk('local')->put($application->rule_data_path, json_encode([
            'requires_manual_check' => false,
            'manual_check_reasons' => [],
            'errors' => [],
        ]));

        $status = $this->service->resolve($application);

        $this->assertFalse($status->requiresManualCheck);
        $this->assertSame([], $status->reasons);
        $this->assertSame([], $status->errors);
    }

    public function test_missing_rule_data_is_not_eligible_for_advice(): void
    {
        $application = (new Application)->forceFill(['id' => 123]);

        $status = $this->service->resolve($application);

        $this->assertTrue($status->requiresManualCheck);
        $this->assertSame(
            [ApplicationRuleDataReviewService::RULE_DATA_UNAVAILABLE],
            $status->reasons,
        );
    }

    public function test_typed_partial_result_is_not_eligible_for_advice(): void
    {
        $application = $this->applicationWithRuleData([
            'result_status' => 'partial_manual',
            'advice_eligible' => false,
            'requires_manual_check' => false,
            'errors' => [],
        ]);

        $status = $this->service->resolve($application);

        $this->assertTrue($status->requiresManualCheck);
        $this->assertSame(
            [ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE],
            $status->reasons,
        );
    }

    public function test_zero_byte_rule_data_is_not_eligible_for_advice(): void
    {
        $application = $this->applicationWithRuleData([]);
        Storage::disk('local')->put($application->rule_data_path, '');

        $status = $this->service->resolve($application);

        $this->assertTrue($status->requiresManualCheck);
        $this->assertSame(
            [ApplicationRuleDataReviewService::RULE_DATA_UNAVAILABLE],
            $status->reasons,
        );
    }

    private function applicationWithRuleData(array $ruleData): Application
    {
        $application = (new Application)->forceFill([
            'id' => 123,
            'rule_data_path' => 'rule_data/123.json',
        ]);
        Storage::disk('local')->put(
            $application->rule_data_path,
            json_encode($ruleData),
        );

        return $application;
    }
}
