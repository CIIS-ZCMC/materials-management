<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 4.8d: a range of pages of one PO file that holds one paper of the Procurement checklist.
 * Written only by PoDocumentSectionService. The page numbers refer to the file itself.
 *
 * @property int $id
 * @property int $po_document_id
 * @property string $paper_key
 * @property int $from_page
 * @property int $to_page
 */
class PoDocumentSection extends Model
{
    protected $table = 'po_document_sections';

    /** The paper key of pages that belong to no checklist line. */
    public const OTHER = 'other';

    /** @return BelongsTo<PoDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(PoDocument::class, 'po_document_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['from_page' => 'integer', 'to_page' => 'integer'];
    }
}
