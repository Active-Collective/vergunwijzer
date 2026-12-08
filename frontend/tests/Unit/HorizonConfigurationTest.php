<?php

namespace Tests\Unit;

use Tests\TestCase;

class HorizonConfigurationTest extends TestCase
{
    public function test_development_has_a_horizon_supervisor(): void
    {
        $this->assertSame(
            3,
            config('horizon.environments.development.supervisor-1.maxProcesses')
        );
    }

    public function test_production_recovery_queue_has_one_worker(): void
    {
        $supervisor = config('horizon.environments.production.supervisor-recovery');

        $this->assertSame(['historical-recovery'], $supervisor['queue']);
        $this->assertSame(1, $supervisor['maxProcesses']);
    }

    public function test_staging_processes_the_recovery_queue_like_production(): void
    {
        $this->assertSame(
            config('horizon.environments.production.supervisor-recovery'),
            config('horizon.environments.staging.supervisor-recovery')
        );
    }
}
