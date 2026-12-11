<?php

namespace App\Events;

use App\Models\TerminationRequest;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Fired after a termination request is sent for approval (step 8.1a). No email in Phases 0-10; Phase 11 may notify the authority. */
class TerminationSentForApproval
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly TerminationRequest $request) {}
}
