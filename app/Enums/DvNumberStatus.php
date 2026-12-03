<?php

namespace App\Enums;

/** Step 7.2: a DV number is Used (handed out) or Void (cancelled with a reason; never used again). */
enum DvNumberStatus: string
{
    case Used = 'used';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Used => 'Used',
            self::Void => 'Voided',
        };
    }
}
