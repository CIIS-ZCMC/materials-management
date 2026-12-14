<?php

namespace App\Enums;

/**
 * DERIVED stage of a replacement request (step 8.2a). Never stored: ReplacementRule::stage() reads it from the dates.
 *
 * Open ............. the supplier was contacted and the delivered lines are "For replacement"
 * NoticeRequested .. the advance notice was requested (the letter from OMCC is uploaded as a document)
 * PullOut .......... 8.2b: the Pull-Out Form was completed
 * Retrieved ........ 8.2b: the supplier retrieved the item
 * Received ......... 8.2b: the replacement was received (the request is finished)
 * Withdrawn ........ MMS cancelled the request before the replacement came
 */
enum ReplacementStage: string
{
    case Open = 'open';
    case NoticeRequested = 'notice_requested';
    case PullOut = 'pull_out';
    case Retrieved = 'retrieved';
    case Received = 'received';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'For replacement',
            self::NoticeRequested => 'Advance notice requested',
            self::PullOut => 'Pull-Out Form done',
            self::Retrieved => 'Retrieved by supplier',
            self::Received => 'Replacement received',
            self::Withdrawn => 'Withdrawn',
        };
    }

    /** True while the request still reserves quantity and accepts actions. */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Received, self::Withdrawn], true);
    }
}
