<?php

namespace Tests\Unit;

use Tests\TestCase;

class EncryptionConfigurationTest extends TestCase
{
    public function test_previous_application_keys_are_configured(): void
    {
        $this->assertIsArray(config('app.previous_keys'));
    }
}
