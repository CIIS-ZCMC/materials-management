<?php

namespace App\Events;

use App\Models\TerminationRequest;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Step 8.1b: the PO became Cancelled or Terminated (outcome on the request). Fired after the commit. No listener yet. */
class TerminationFinalized
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly TerminationRequest $request) {}
}
