<?php

namespace App\Events;

use App\Models\TerminationRequest;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Step 8.1b (PHASE-8-PLAN T7): MMS pressed "Send to Legal" on an approved termination request. Fired once, after the commit.
 * No listener yet: Phase 11 sends the email to the Legal Office (with the upload link for the Notice of Termination).
 */
class NoticeToTerminateRequested
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly TerminationRequest $request) {}
}
