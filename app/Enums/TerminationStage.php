<?php

namespace App\Enums;

/**
 * DERIVED stage of a termination request (step 8.1a). Never stored: TerminationRule::stage() reads it from the dates.
 *
 * Received ...... the end-user's request was typed in by MMS (cancel.initiate)
 * Verified ...... MMS checked the report or supporting information
 * ForApproval ... sent to the approving authority (the PO is "For termination approval")
 * Approved ...... the authority approved (the PO is "For termination"); 8.1b sends it to Legal
 * WithLegal ..... 8.1b: Legal was asked for the Notice of Termination
 * Finalized ..... 8.1b: the PO is Cancelled or Terminated
 * Disapproved / Withdrawn  the request ended; the PO is back to Verified
 */
enum TerminationStage: string
{
    case Received = 'received';
    case Verified = 'verified';
    case ForApproval = 'for_approval';
    case Approved = 'approved';
    case WithLegal = 'with_legal';
    case Finalized = 'finalized';
    case Disapproved = 'disapproved';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Received',
            self::Verified => 'Verified by MMS',
            self::ForApproval => 'Waiting for approval',
            self::Approved => 'Approved',
            self::WithLegal => 'With Legal',
            self::Finalized => 'Finalized',
            self::Disapproved => 'Disapproved',
            self::Withdrawn => 'Withdrawn',
        };
    }

    /** True while the request still blocks a new one. */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Finalized, self::Disapproved, self::Withdrawn], true);
    }
}
