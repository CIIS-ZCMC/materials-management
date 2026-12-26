<?php

namespace App\Models;

use App\Enums\PoDocumentStatus;
use App\Enums\PoDocumentType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $purchase_order_id
 * @property int|null $delivery_id
 * @property int|null $termination_request_id
 * @property int|null $replacement_request_id
 * @property PoDocumentType $type
 * @property string $original_name
 * @property string $stored_path
 * @property string|null $original_path
 * @property string $mime
 * @property int $size_bytes
 * @property int $uploaded_by
 * @property int $sort_order
 * @property PoDocumentStatus $status
 * @property string|null $void_reason
 * @property string|null $late_reason
 * @property int|null $page_count
 * @property int|null $voided_by
 * @property Carbon|null $voided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PurchaseOrder $purchaseOrder
 * @property-read Delivery|null $delivery
 * @property-read TerminationRequest|null $terminationRequest
 * @property-read ReplacementRequest|null $replacementRequest
 * @property-read User $uploader
 *
 * Not mass-assignable on purpose: status, void_reason, voided_by, voided_at (only
 * PoDocumentService::void() and replace() set them, with a reason) and page_count (only the
 * consolidated PDF builder sets it, and, for a file that has none yet, PoDocumentSectionService, step 4.8d).
 *
 * Files live on the PRIVATE disk (storage/app/private). Never expose
 * stored_path to the browser; files are streamed through authorized routes.
 */
#[Fillable([
    'purchase_order_id',
    'delivery_id',
    'termination_request_id',
    'replacement_request_id',
    'type',
    'original_name',
    'stored_path',
    'original_path',
    'mime',
    'size_bytes',
    'uploaded_by',
    'sort_order',
])]
class PoDocument extends Model
{
    /** Defaults for a new, unsaved model (the database has the same one). */
    protected $attributes = [
        'status' => 'active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PoDocumentType::class,
            'status' => PoDocumentStatus::class,
            'size_bytes' => 'integer',
            'sort_order' => 'integer',
            'page_count' => 'integer',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * The delivery this file belongs to (step 5.3); null for a file of the PO itself.
     *
     * @return BelongsTo<Delivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * The termination request this file belongs to (step 8.1b: Notice of Termination, supporting documents); null otherwise.
     * Such a file is never part of the PO Bundle or the combined PDF.
     *
     * @return BelongsTo<TerminationRequest, $this>
     */
    public function terminationRequest(): BelongsTo
    {
        return $this->belongsTo(TerminationRequest::class);
    }

    /**
     * Step 8.2a: the replacement request this file belongs to (the Advance Notice Letter); null otherwise.
     * Such a file is never part of the PO Bundle or the combined PDF.
     *
     * @return BelongsTo<ReplacementRequest, $this>
     */
    public function replacementRequest(): BelongsTo
    {
        return $this->belongsTo(ReplacementRequest::class);
    }

    /**
     * Step 4.8d: the page marks of this file (which paper of the Procurement checklist sits on which pages).
     * Deleted with the file; removed by PoDocumentService when the file is voided or replaced.
     *
     * @return HasMany<PoDocumentSection, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(PoDocumentSection::class, 'po_document_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}