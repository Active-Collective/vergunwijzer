<?php

namespace Tests\Unit;

use App\Contracts\Zaaksysteem;
use App\Exceptions\QuickScanRequestFailed;
use App\Jobs\FetchApplicationRuleDataJob;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ExternalApiService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class FetchApplicationRuleDataJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_is_unique_per_application_for_seven_days(): void
    {
        $application = (new Application)->forceFill(['id' => 123]);
        $job = new FetchApplicationRuleDataJob($application, 'application_details_123.xml');

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('123', $job->uniqueId());
        $this->assertSame(604800, $job->uniqueFor);
    }

    public function test_temporary_quickscan_failure_is_backed_off_without_failing_the_queue_job(): void
    {
        Event::fake();
        $application = Application::create([
            'description' => 'Testaanvraag',
            'is_fetching_details' => true,
        ]);
        $exception = new QuickScanRequestFailed(
            $application->id,
            503,
            'upstream_error',
            'core_rules',
            true,
        );
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchApplicationRuleData')
            ->once()
            ->with($application->id, 'application_details_123.xml')
            ->andThrow($exception);

        $job = new FetchApplicationRuleDataJob(
            $application,
            'application_details_123.xml',
        );
        // Een eerste, tijdelijke hapering (503) herstelt met de volgende poging: niet naar Sentry.
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldNotReceive('report');
        $this->app->instance(ExceptionHandler::class, $handler);

        $result = $job->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertFalse($result);
        $application->refresh();
        $this->assertSame(
            ApplicationRuleDataRecoveryService::RETRY_WAIT,
            $application->rule_data_recovery_status,
        );
        $this->assertSame(1, $application->rule_data_recovery_attempts);
        $this->assertFalse((bool) $application->is_fetching_details);
    }

    public function test_a_repeated_temporary_failure_is_reported(): void
    {
        Event::fake();
        $application = Application::create(['description' => 'Testaanvraag']);
        $application->forceFill(['rule_data_recovery_attempts' => 1])->saveQuietly();
        $exception = new QuickScanRequestFailed($application->id, 503, 'upstream_error', 'core_rules', true);
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchApplicationRuleData')->once()->andThrow($exception);
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once()->with($exception);
        $this->app->instance(ExceptionHandler::class, $handler);

        (new FetchApplicationRuleDataJob($application, 'application_details_123.xml'))->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertSame(2, $application->fresh()->rule_data_recovery_attempts);
    }

    public function test_withdrawn_application_is_tried_and_a_404_makes_it_not_applicable_without_reporting(): void
    {
        Event::fake();
        $application = Application::create([
            'description' => 'Testaanvraag',
            'dso_number' => 9999001,
            'status' => 'Ingetrokken',
            'is_fetching_details' => true,
        ]);
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchApplicationRuleData')
            ->once()
            ->andThrow(new QuickScanRequestFailed($application->id, 404, 'source_not_found', 'core_rules', false));
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldNotReceive('report');
        $this->app->instance(ExceptionHandler::class, $handler);

        $result = (new FetchApplicationRuleDataJob($application, 'application_details_123.xml'))->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertFalse($result);
        $application->refresh();
        $this->assertSame(
            ApplicationRuleDataRecoveryService::NOT_APPLICABLE,
            $application->rule_data_recovery_status,
        );
        $this->assertSame('source_not_found', $application->rule_data_last_error_code);
    }
}
