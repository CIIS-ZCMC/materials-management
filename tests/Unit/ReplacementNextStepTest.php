<?php

namespace Tests\Unit;

use App\Support\NextStepRule;
use PHPUnit\Framework\TestCase;

/*
| Step 8.2a: the Flow B steps of "Your next step". Pure function. Run: php artisan test --filter=ReplacementNextStepTest
*/
class ReplacementNextStepTest extends TestCase
{
    public function test_a_notifier_is_asked_to_request_the_advance_notice(): void
    {
        $step = NextStepRule::resolve('verified', ['can_notify_replacement' => true, 'replacement_needs_notice' => 1]);

        $this->assertSame('request_advance_notice', $step['key']);
        $this->assertSame('action', $step['tone']);
        $this->assertSame('replacements', $step['tab']);
    }

    public function test_then_to_upload_the_letter(): void
    {
        $step = NextStepRule::resolve('verified', ['can_notify_replacement' => true, 'replacement_needs_letter' => 1]);

        $this->assertSame('upload_advance_letter', $step['key']);
        $this->assertSame('replacements', $step['tab']);
    }

    public function test_the_notice_comes_before_the_letter(): void
    {
        $step = NextStepRule::resolve('verified', ['can_notify_replacement' => true, 'replacement_needs_notice' => 1, 'replacement_needs_letter' => 1]);

        $this->assertSame('request_advance_notice', $step['key']);
    }

    public function test_nobody_else_gets_a_replacement_step(): void
    {
        $this->assertNotSame('request_advance_notice', NextStepRule::resolve('verified', ['replacement_needs_notice' => 2])['key'] ?? null);
        $this->assertNull(NextStepRule::resolve('verified', ['can_notify_replacement' => true]));
    }
}
