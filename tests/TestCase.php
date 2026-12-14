<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Step 8.3b: the grace-period lock is off in every test unless the test turns it on (DelayLockTest does, in its own setUp).
        // Older tests build POs with old fixed dates, which would otherwise count as "past grace" and refuse new deliveries.
        config(['mms.delivery.lock_after_grace' => false]);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}