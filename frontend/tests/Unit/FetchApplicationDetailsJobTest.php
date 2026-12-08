<?php

namespace Tests\Unit;

use App\Contracts\Zaaksysteem;
use App\Exceptions\QuickScanRequestFailed;
use App\Jobs\FetchApplicationDetailsJob;
use App\Jobs\FetchApplicationRuleDataJob;
use App\Models\Application;
use App\Services\ApplicationRuleDataRecoveryService;
use App\Services\ExternalApiService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionProperty;
use Tests\TestCase;

class FetchApplicationDetailsJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_is_unique_per_application_for_seven_days(): void
    {
        $application = (new Application)->forceFill(['id' => 123]);
        $job = new FetchApplicationDetailsJob($application);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('123', $job->uniqueId());
        $this->assertSame(604800, $job->uniqueFor);
    }

    public function test_missing_source_application_stops_recovery_without_dispatching_rule_data(): void
    {
        Event::fake();
        Queue::fake();
        $application = Application::create([
            'description' => 'Historische testaanvraag',
            'dso_number' => 9999001,
            'is_fetching_details' => true,
        ]);
        $exception = new QuickScanRequestFailed(
            $application->id,
            404,
            'source_not_found',
            'application_details',
            false,
        );
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchAdditionalApplicationDetails')
            ->once()
            ->with(9999001, $application->id)
            ->andThrow($exception);
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once()->with($exception);
        $this->app->instance(ExceptionHandler::class, $handler);

        $result = (new FetchApplicationDetailsJob(
            $application,
            true,
        ))->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertFalse($result);
        $application->refresh();
        $this->assertSame(
            ApplicationRuleDataRecoveryService::MANUAL_REVIEW,
            $application->rule_data_recovery_status,
        );
        $this->assertSame('source_not_found', $application->rule_data_last_error_code);
        $this->assertFalse((bool) $application->is_fetching_details);
        Queue::assertNotPushed(FetchApplicationRuleDataJob::class);
    }

    public function test_withdrawn_application_is_tried_and_a_404_makes_it_not_applicable_without_reporting(): void
    {
        Event::fake();
        Queue::fake();
        $application = Application::create([
            'description' => 'Testaanvraag',
            'dso_number' => 9999001,
            'status' => 'Ingetrokken',
            'is_fetching_details' => true,
        ]);
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchAdditionalApplicationDetails')
            ->once()
            ->with(9999001, $application->id)
            ->andThrow(new QuickScanRequestFailed($application->id, 404, 'source_not_found', 'application_details', false));
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldNotReceive('report');
        $this->app->instance(ExceptionHandler::class, $handler);

        $result = (new FetchApplicationDetailsJob($application))->handle(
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
        $this->assertFalse((bool) $application->is_fetching_details);
        Queue::assertNotPushed(FetchApplicationRuleDataJob::class);
    }

    public function test_withdrawn_application_still_available_at_the_source_is_not_skipped(): void
    {
        Event::fake();
        Queue::fake();
        $application = Application::create([
            'description' => 'Testaanvraag',
            'dso_number' => 9999002,
            'status' => 'Afgebroken',
            'is_fetching_details' => true,
        ]);
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchAdditionalApplicationDetails')->once()->andReturn('');

        (new FetchApplicationDetailsJob($application))->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertNotSame(
            ApplicationRuleDataRecoveryService::NOT_APPLICABLE,
            $application->refresh()->rule_data_recovery_status,
        );
    }

    public function test_missing_dso_number_skips_the_quickscan_call_entirely(): void
    {
        Event::fake();
        Queue::fake();
        $application = Application::create([
            'description' => 'Testaanvraag zonder dso_number',
            'dso_number' => null,
            'is_fetching_details' => true,
        ]);
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldNotReceive('fetchAdditionalApplicationDetails');

        $result = (new FetchApplicationDetailsJob($application))->handle(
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
        $this->assertFalse((bool) $application->is_fetching_details);
        Queue::assertNotPushed(FetchApplicationRuleDataJob::class);
    }

    public function test_historical_recovery_keeps_the_child_job_on_the_recovery_queue_without_zaaksysteem_refresh(): void
    {
        Event::fake();
        Queue::fake();
        Storage::fake('local');
        $application = Application::create([
            'description' => 'Historische testaanvraag',
            'dso_number' => 9999001,
            'is_fetching_details' => true,
        ]);
        $apiService = Mockery::mock(ExternalApiService::class);
        $apiService->shouldReceive('fetchAdditionalApplicationDetails')
            ->once()
            ->with(9999001, $application->id)
            ->andReturn('<root />');
        $job = (new FetchApplicationDetailsJob($application, true))
            ->onQueue('historical-recovery');

        $result = $job->handle(
            $apiService,
            app(ApplicationRuleDataRecoveryService::class),
            app(Zaaksysteem::class),
        );

        $this->assertTrue($result);
        $this->assertSame(
            ApplicationRuleDataRecoveryService::PENDING,
            $application->refresh()->rule_data_recovery_status,
        );
        Queue::assertPushed(
            FetchApplicationRuleDataJob::class,
            function (FetchApplicationRuleDataJob $job): bool {
                $refreshProperty = new ReflectionProperty(
                    $job,
                    'refreshApplicationFromZaaksysteem',
                );

                return $job->queue === 'historical-recovery'
                    && $refreshProperty->getValue($job) === false;
            },
        );
    }
}
