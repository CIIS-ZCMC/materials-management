<?php

namespace App\Enums;

use App\Enums\Concerns\HasTransitions;

/**
 * STORED status of a payment review (step 7.1, Part 4 step 1).
 *
 * Open ..... the review is being worked on; its deliveries are reserved (no other open review may take them)
 * Voided ... a wrong review, kept on record with a reason; its deliveries are free again
 *
 * Whether an open review is READY for a DV is never stored: PaymentReadinessRule works it out each time.
 */
enum PaymentReviewStatus: string implements Transitionable
{
    use HasTransitions;

    case Open = 'open';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Voided => 'Voided',
        };
    }

    public function allowedNext(): array
    {
        return match ($this) {
            self::Open => [self::Voided],
            self::Voided => [],
        };
    }

    public function requiresReasonFor(Transitionable $to): bool
    {
        return $to === self::Voided;
    }
}
