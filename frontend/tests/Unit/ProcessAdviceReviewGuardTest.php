<?php

namespace Tests\Unit;

use App\Jobs\ProcessAdvice;
use App\Models\Application;
use App\Services\ApplicationRuleDataReviewService;
use App\Services\ExternalApiService;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class ProcessAdviceReviewGuardTest extends TestCase
{
    public function test_job_does_not_call_the_llm_when_rule_data_requires_review(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('rule_data/123.json', json_encode([
            'requires_manual_check' => true,
            'manual_check_reasons' => [
                ApplicationRuleDataReviewService::UPSTREAM_DATA_INCOMPLETE,
            ],
            'errors' => [['service' => 'rp']],
        ]));

        $application = (new Application)->forceFill([
            'id' => 123,
            'rule_data_path' => 'rule_data/123.json',
            'is_generating_advice' => true,
        ]);
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldNotReceive('generateAdvice');

        $job = new ProcessAdvice($application, []);
        $job->handle(
            $apiService,
            app(ApplicationRuleDataReviewService::class),
        );

        $apiService->shouldNotHaveReceived('generateAdvice');
    }
}
