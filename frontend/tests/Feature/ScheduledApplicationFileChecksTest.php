<?php

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

class ScheduledApplicationFileChecksTest extends TestCase
{
    public function test_application_file_checks_are_not_scheduled_outside_production(): void
    {
        config()->set('services.quickscan.schedule_application_file_checks', false);

        $this->assertFalse($this->hasApplicationFileCheck());
    }

    public function test_application_file_checks_can_be_scheduled_for_production(): void
    {
        config()->set('services.quickscan.schedule_application_file_checks', true);

        $event = $this->applicationFileCheck();

        $this->assertNotNull($event);
        $this->assertStringContainsString('--limit=3', $event->command);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function hasApplicationFileCheck(): bool
    {
        return $this->applicationFileCheck() !== null;
    }

    private function applicationFileCheck(): mixed
    {
        return collect(app(Kernel::class)->resolveConsoleSchedule()->events())
            ->first(fn ($event): bool => str_contains(
                $event->command ?? '',
                'applications:check-files'
            ));
    }
}
