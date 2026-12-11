<?php

namespace App\Events;

use App\Models\TerminationRequest;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Fired after the approving authority's decision is recorded (step 8.1a). No listener yet. */
class TerminationDecided
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly TerminationRequest $request) {}
}
