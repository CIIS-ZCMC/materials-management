<?php

namespace App\Support;

use App\Enums\PropertyDocumentStatus;
use App\Models\PropertyDocument;

/**
 * Which property documents may be printed (step 6.3). Same style as PoPrintRule: a plain message when blocked, null
 * when allowed. Only an ISSUED document prints; a voided one keeps its number but is never printed again.
 */
final class PropertyPrintRule
{
    public static function blockReason(PropertyDocument $document): ?string
    {
        if ($document->status !== PropertyDocumentStatus::Issued) {
            return "This {$document->type->label()} was voided and can no longer be printed.";
        }

        return null;
    }
}
