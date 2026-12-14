<?php

namespace App\Events;

use App\Models\ReplacementRequest;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Step 8.2a (PHASE-8-PLAN R2): MMS pressed "Request advance notice" on a replacement request. Fired once, after the commit.
 * No listener yet: Phase 11 sends the advance notice / recommendation from OMCC to the supplier.
 */
class ReplacementNoticeRequested
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly ReplacementRequest $request) {}
}
