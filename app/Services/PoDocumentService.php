<?php

namespace App\Services;

use App\Enums\PoDocumentStatus;
use App\Enums\PoDocumentType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\PoDocument;
use App\Models\PoDocumentSection;
use App\Models\PurchaseOrder;
use App\Models\ReplacementRequest;
use App\Models\TerminationRequest;
use App\Models\User;
use App\Support\Audit;
use App\Support\DeliveryDocumentRule;
use App\Support\DisplayTime;
use App\Support\ImagePdf;
use App\Support\PoDocumentChecklist;
use App\Support\PoDocumentOrder;
use App\Support\PoDocumentRule;
use App\Support\Qpdf;
use App\Support\StatusTransition;
use App\Support\ReplacementRule;
use App\Support\TerminationRule;
use Exception;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The documents of a PO (steps 4.2, 4.2b and 4.2c). This service does not check permissions
 * (the Form Request and the Policy do); it checks the PO status rules (PoDocumentRule)
 * again inside each transaction, with the PO row locked.
 *
 * uploadMany() (step 4.2c; it replaced the one-file upload()): a request holds groups, each a
 * document type with one or more files.
 *   1. Check EVERY file itself first (real content, qpdf for PDFs, image rules). Bad files are
 *      reported together (error key groups.i.files.j) and nothing touches the database or the disk.
 *   2. In ONE database transaction, with the PO row locked: check PoDocumentRule, write all the files
 *      to the PRIVATE disk under random names, create the po_documents rows (page numbers continue
 *      after the last one: groups top to bottom, files in the order chosen) and write one audit entry
 *      per file (log "po", the type in the text, one shared "batch" id).
 *      Since 4.2b an upload NEVER changes the PO status; submit() does.
 *   3. If anything in step 2 fails, the transaction is rolled back and every file already written is
 *      deleted: all or nothing.
 *
 * submit():  draft -> uploaded through StatusTransition::apply() (needs one active document).
 * remove():  a real delete, draft only (row and files); the page numbers close the gap.
 * void():    uploaded and escalated POs: a wrong document stays on record, with a reason (step 4.3).
 * replace(): void + a new file in the same place (step 4.3).
 *
 * Step 4.3: this service never builds the consolidated PDF. The controller calls
 * PoConsolidatedPdfService::rebuild() AFTER each change is committed, so a failed merge
 * can never undo an upload, void or reorder.
 * move():    swaps a document with the next or previous ACTIVE one. Who may, and at which PO status, is
 *            PoDocumentRule::REORDER (Procurement: draft and escalated; MMS staff: uploaded, step 4.2d).
 * fileResponse(): streams one stored PDF inline through an authorized route.
 *
 * Step 5.3: the same service also stores the files of a DELIVERY (DR, OR, IAR ...). A delivery file is a
 * po_documents row with a delivery_id. uploadMany() takes an optional Delivery; voidDeliveryDocument(),
 * replaceForDelivery() and voidAllOfDelivery() are the delivery versions of void/replace. Everything that
 * is PO-level (rowsFor PO checklist, move, void, remove, submit, hasActive) ignores delivery files, and
 * everything delivery-level ignores PO files. Delivery events go to the "delivery" log with the delivery as
 * subject. Moving a delivery file is not possible: the PDF order inside a delivery comes from the type list.
 *
 * Step 8.1b: the same service also stores the files of a TERMINATION REQUEST (Notice of Termination, supporting
 * documents): a po_documents row with termination_request_id. uploadMany() takes an optional TerminationRequest (types
 * of stage "exception" only, TerminationRule::uploadBlockReason under the PO and request locks); voidTerminationDocument()
 * voids one. These files are never merged (PoDocumentOrder::included() is false for them), never in the page index or the
 * PO checklist, and every PO-level and delivery-level action ignores them. Events go to the "po" log with the PO as subject.
 *
 * A JPG or PNG becomes a one-page PDF at upload. stored_path is always the PDF
 * that step 4.3 merges; original_path keeps the uploaded image.
 * Errors that belong to a button use the error key "form"; the file box uses "file".
 */
final class PoDocumentService
{
    /** The private disk: storage/app/private, never served directly. */
    public const DISK = 'local';

    /** Images above this many pixels are refused (a small PNG can unpack to a huge image). */
    private const MAX_PIXELS = 36_000_000;

    /** Brands of an HEIC/HEIF file (bytes 8 to 11, after "ftyp"). */
    private const HEIC_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs', 'mif1', 'msf1'];

    private const MIME = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];

    /** Per-file limit as text for messages and the page, for example "10". */
    public static function maxMegabytes(): string
    {
        $mb = (int) config('mms.uploads.max_size_kb') / 1024;

        return rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.');
    }

    /**
     * Saves the files of every group, all or nothing. The Form Request has checked the shape, the types
     * and the totals; the type and the "once per request" rule are checked here again, because this is
     * the one place that writes.
     *
     * @param  list<array{type: string, paper?: string, files: list<UploadedFile>}>  $groups  "paper" only for single_paper (step 4.8e)
     * @param  Delivery|null  $delivery  null = the PO's own files (PO types only); a delivery = its files (delivery types only)
     * @param  TerminationRequest|null  $termination  step 8.1b: the files of a termination request (exception types only);
     *                                                never together with a delivery
     * @param  ReplacementRequest|null  $replacement  step 8.2a: the Advance Notice Letter of a replacement request;
     *                                                never together with a delivery or a termination request
     * @return list<PoDocument> the new documents in page order
     *
     * @throws ValidationException groups.i.type, groups.i.files.j (one message per bad file) or "form" (the status rule)
     */
    public function uploadMany(PurchaseOrder $po, array $groups, User $actor, ?Delivery $delivery = null, ?TerminationRequest $termination = null, ?ReplacementRequest $replacement = null, ?string $lateReason = null): array
    {
        abort_if($delivery !== null && $delivery->purchase_order_id !== $po->getKey(), 404);
        abort_if($termination !== null && ((int) $termination->purchase_order_id !== (int) $po->getKey() || $delivery !== null), 404);
        abort_if($replacement !== null && ((int) $replacement->purchase_order_id !== (int) $po->getKey() || $delivery !== null || $termination !== null), 404);

        $errors = [];
        $prepared = [];
        $seen = [];
        $poFiles = $delivery === null && $termination === null && $replacement === null;
        $papers = $poFiles ? PoDocumentSectionService::paperChoices($po) : [];

        foreach (array_values($groups) as $i => $group) {
            $type = PoDocumentType::tryFrom((string) ($group['type'] ?? ''));

            $accepted = $type !== null && match (true) {
                $termination !== null => PoDocumentChecklist::isTerminationType($type->value),
                $replacement !== null => PoDocumentChecklist::isReplacementType($type->value),
                $delivery !== null => PoDocumentChecklist::isDeliveryType($type->value),
                default => $type === PoDocumentType::SinglePaper || PoDocumentChecklist::isSelectable($type->value),
            };
            $paper = $type === PoDocumentType::SinglePaper ? (string) ($group['paper'] ?? '') : '';

            if ($type === null || ! $accepted) {
                $errors["groups.{$i}.type"] = 'This document type cannot be added here. Choose a type from the list.';

                continue;
            }

            if ($type === PoDocumentType::SinglePaper && ! isset($papers[$paper])) {
                $errors["groups.{$i}.paper"] = 'Choose a paper of this PO\'s checklist.';

                continue;
            }

            if (isset($seen["{$type->value}:{$paper}"])) {
                $errors["groups.{$i}.type"] = 'Each document type can be chosen once in the same upload. Put all the files of that type in one row.';

                continue;
            }

            $seen["{$type->value}:{$paper}"] = true;

            foreach (array_values((array) ($group['files'] ?? [])) as $j => $file) {
                try {
                    $kind = $this->inspect($file);
                    $pages = $paper === '' ? null : $this->countPages($file, $kind);
                    $prepared[] = [
                        'paper' => $paper,
                        'paper_label' => $paper === '' ? null : $papers[$paper],
                        'pages' => $pages,
                        'type' => $type,
                        'file' => $file,
                        'kind' => $kind,
                        'pdf' => $kind === 'pdf' ? null : $this->imageToPdf($file, $kind),
                    ];
                } catch (ValidationException $e) {
                    // inspect() and imageToPdf() report under "file"; here the message belongs to this one file.
                    $errors["groups.{$i}.files.{$j}"] = (string) ($e->errors()['file'][0] ?? 'The file could not be used.');
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($prepared === []) {
            throw ValidationException::withMessages(['groups' => 'Choose a document type and at least one file.']);
        }

        $disk = Storage::disk(self::DISK);
        $directory = 'po-documents/'.$po->getKey();
        $batch = (string) Str::uuid();
        $written = [];

        try {
            return DB::transaction(function () use ($po, $delivery, $termination, $replacement, $prepared, $actor, $disk, $directory, $batch, $lateReason, $poFiles, &$written): array {
                // Lock order everywhere: the PO row first, then the delivery (or termination request) row.
                $locked = $this->lock($po);
                $lockedDelivery = $delivery === null ? null : $this->lockDelivery($locked, $delivery);
                $lockedTermination = $termination === null ? null : $this->lockTermination($locked, $termination);
                $lockedReplacement = $replacement === null ? null : $this->lockReplacement($locked, $replacement);

                // Step 4.8j: checked again here, with the PO locked (it may have been verified after the page loaded).
                $late = $poFiles && PoDocumentRule::acceptsLateAdd($locked);
                $lateReason = $late ? trim((string) $lateReason) : '';

                if ($late) {
                    abort_unless(PoDocumentRule::mayAddLate($actor), 403);

                    if (mb_strlen($lateReason) < PoDocumentRule::lateReasonMin()) {
                        throw ValidationException::withMessages(['late_reason' => 'This PO is already verified. Say why this paper is added now.']);
                    }
                }

                $this->assertAllowed(match (true) {
                    $lockedTermination !== null => TerminationRule::uploadBlockReason(
                        $lockedTermination,
                        $locked,
                        array_values(array_unique(array_map(fn (array $item) => $item['type']->value, $prepared))),
                    ),
                    $lockedReplacement !== null => ReplacementRule::uploadBlockReason(
                        $lockedReplacement,
                        $locked,
                        array_values(array_unique(array_map(fn (array $item) => $item['type']->value, $prepared))),
                    ),
                    $lockedDelivery !== null => DeliveryDocumentRule::addBlockReason($lockedDelivery),
                    default => $late ? null : PoDocumentRule::addBlockReason($locked),
                }, 'form');

                $order = (int) PoDocument::query()->where('purchase_order_id', $locked->getKey())->max('sort_order') + 1;
                $created = [];
                $sections = [];

                // Step 4.8e: the pages of single-paper files are written for ALL files first, then the checklist follows once per paper.
                $documents = [];

                foreach ($prepared as $index => $item) {
                    $documents[$index] = $this->persist($locked, $item['file'], $item['type'], $actor, $item['kind'], $item['pdf'], $disk, $directory, (string) Str::uuid(), $order + $index, $lockedDelivery?->getKey(), $written, $lockedTermination?->getKey(), $lockedReplacement?->getKey());

                    if ($late) {
                        $documents[$index]->forceFill(['late_reason' => $lateReason])->save();
                    }

                    if ($item['paper'] !== '') {
                        PoDocumentSectionService::wholeFile($documents[$index], $item['paper'], (int) $item['pages'], $actor);
                    }
                }

                // Step 4.8j part 2: before the audit entries, so they record the final place of each file.
                if ($poFiles && ! $late && config('mms.documents.order') === 'groups') {
                    $this->placeBySamePaper($locked, $documents, $prepared);
                }

                foreach ($prepared as $index => $item) {
                    /** @var PoDocumentType $type */
                    $type = $item['type'];
                    $document = $documents[$index];
                    $originalName = $document->original_name;
                    $paper = $item['paper'];
                    $checklist = ['old' => [], 'new' => []];

                    // The same service call as "Mark what is inside". The result goes into this file's audit entry.
                    if ($paper !== '' && ! isset($sections[$paper])) {
                        $checklist = app(PoChecklistService::class)->syncFromPages($locked, [$paper], $actor, $lateReason === '' ? null : $lateReason);
                        $sections[$paper] = true;
                    }

                    Audit::log(
                        event: $late ? 'late_paper_added' : 'document_uploaded',
                        subject: $lockedDelivery ?? $locked,
                        description: match (true) {
                            $lockedTermination !== null => "Uploaded {$type->label()} ({$originalName}) to termination request #{$lockedTermination->id} of PO {$locked->po_number}",
                            $lockedReplacement !== null => "Uploaded {$type->label()} ({$originalName}) to replacement request #{$lockedReplacement->id} of PO {$locked->po_number}",
                            $lockedDelivery !== null => "Uploaded {$type->label()} ({$originalName}) to delivery {$lockedDelivery->iar_number} of PO {$locked->po_number}",
                            $late => "Added {$type->label()} ({$originalName}) to PO {$locked->po_number} after verification",
                            default => "Uploaded {$type->label()} ({$originalName}) to PO {$locked->po_number}",
                        },
                        reason: $late ? $lateReason : null,
                        new: ['documents' => "{$type->label()}: {$originalName}"] + ($paper === '' ? [] : ['paper' => $item['paper_label']])
                            + ($document->relationLoaded('placedAfter') ? ['placed_after' => $document->getRelation('placedAfter')->original_name] : [])
                            + $checklist['new'],
                        extra: array_filter([
                            'document_id' => $document->getKey(),
                            'sort_order' => $document->sort_order,
                            'batch' => $batch,
                            'files_in_request' => count($prepared),
                            'purchase_order_id' => $locked->getKey(),
                            'termination_request_id' => $lockedTermination?->getKey(),
                            'replacement_request_id' => $lockedReplacement?->getKey(),
                        ], fn ($value) => $value !== null),
                        causer: $actor,
                        log: $lockedDelivery === null ? 'po' : 'delivery',
                    );

                    $created[] = $document;
                }

                return $created;
            });
        } catch (Throwable $e) {
            if ($written !== []) {
                $disk->delete($written);
            }

            throw $e;
        }
    }

    /**
     * "Submit to Reviewer": draft -> uploaded, in one transaction with the PO row locked.
     * The status change is logged by StatusTransition::apply() (log "po", event status_changed).
     *
     * @throws ValidationException error key "form"
     */
    public function submit(PurchaseOrder $po): void
    {
        DB::transaction(function () use ($po): void {
            $locked = $this->lock($po);

            $this->assertAllowed(PoDocumentRule::submitBlockReason($locked), 'form');

            $count = PoDocument::query()
                ->where('purchase_order_id', $locked->getKey())
                ->whereNull('delivery_id')
                ->whereNull('termination_request_id')->whereNull('replacement_request_id')
                ->where('status', PoDocumentStatus::Active->value)
                ->count();

            if ($count === 0) {
                throw ValidationException::withMessages([
                    'form' => 'Upload at least one document before submitting the PO to the PO Reviewer.',
                ]);
            }

            // Step 4.8e part 5: only when the switch is on.
            if (($reason = app(\App\Services\PoChecklistService::class)->papersBlockReason($locked)) !== null) {
                throw ValidationException::withMessages(['form' => $reason]);
            }

            StatusTransition::apply(
                $locked,
                'status',
                PurchaseOrderStatus::Uploaded,
                extra: ['documents' => $count],
                log: 'po',
            );
        });
    }

    /**
     * Step 4.8j part 2: moves each new single-paper file to right after the last active PO file that holds the same paper
     * (a marked bundle or another single-paper file). Whole files only, so pages inside a file are never reshuffled.
     * A file that moves gets the relation "placedAfter" (for the message and the audit entry; nothing is stored).
     * The caller holds the PO lock.
     *
     * @param  array<int, PoDocument>  $documents  the new files of this upload, by the same index as $prepared
     * @param  array<int, array<string, mixed>>  $prepared
     */
    private function placeBySamePaper(PurchaseOrder $locked, array $documents, array $prepared): void
    {
        $rows = fn () => PoDocument::query()->where('purchase_order_id', $locked->getKey());
        // Files of this upload that are not placed yet: they cannot be the file another one is placed after.
        $waiting = array_map(fn (PoDocument $document) => $document->getKey(), $documents);

        foreach ($prepared as $index => $item) {
            $document = $documents[$index];
            $waiting = array_values(array_diff($waiting, [$document->getKey()]));

            if ($item['paper'] === '') {
                continue;
            }

            $anchor = $rows()
                ->whereKeyNot($document->getKey())
                ->whereNotIn('id', $waiting)
                ->whereNull('delivery_id')->whereNull('termination_request_id')->whereNull('replacement_request_id')
                ->where('status', PoDocumentStatus::Active->value)
                ->whereHas('sections', fn ($query) => $query->where('paper_key', $item['paper']))
                ->orderByDesc('sort_order')
                ->first();

            if ($anchor === null) {
                continue;
            }

            $from = (int) $rows()->whereKey($document->getKey())->value('sort_order');
            $between = $rows()->where('sort_order', '>', $anchor->sort_order)->where('sort_order', '<', $from)
                ->orderByDesc('sort_order')->get();

            if ($between->isEmpty()) {
                continue;
            }

            // (purchase_order_id, sort_order) is unique: park the new file, then shift the others, highest number first.
            $document->forceFill(['sort_order' => (int) $rows()->max('sort_order') + 1])->save();

            foreach ($between as $later) {
                $later->sort_order = $later->sort_order + 1;
                $later->save();
            }

            $document->forceFill(['sort_order' => $anchor->sort_order + 1])->save();
            $document->setRelation('placedAfter', $anchor);
        }

        // A later file of the same upload may have shifted an earlier one.
        foreach ($documents as $document) {
            $document->sort_order = (int) $rows()->whereKey($document->getKey())->value('sort_order');
            $document->syncOriginalAttribute('sort_order');
        }
    }

    /**
     * Deletes a document (row and files). Draft only: later a wrong document is voided with a
     * reason (step 4.3). The page numbers after it move up by one, so there is no gap.
     * The files are deleted after the commit, so a rollback never loses a file.
     *
     * @throws ValidationException error key "form"
     */
    public function remove(PurchaseOrder $po, PoDocument $document, User $actor): void
    {
        $paths = DB::transaction(function () use ($po, $document, $actor): array {
            $locked = $this->lock($po);

            $this->assertAllowed(PoDocumentRule::removeBlockReason($locked), 'form');

            $target = PoDocument::query()
                ->whereKey($document->getKey())
                ->where('purchase_order_id', $locked->getKey())
                ->whereNull('delivery_id')
                ->whereNull('termination_request_id')->whereNull('replacement_request_id')
                ->lockForUpdate()
                ->firstOrFail();

            $position = $target->sort_order;
            $summary = "{$target->type->label()}: {$target->original_name}";
            $paths = array_values(array_filter([$target->stored_path, $target->original_path]));

            // Step 4.8d: the page marks of the file go with it (the foreign key would do it too; this keeps the count for the audit).
            $forgotten = PoDocumentSectionService::forgetFor($locked, $target, $actor);

            $target->delete();

            // Close the gap one row at a time, lowest first: each row moves into the number just freed.
            PoDocument::query()
                ->where('purchase_order_id', $locked->getKey())
                ->where('sort_order', '>', $position)
                ->orderBy('sort_order')
                ->get()
                ->each(function (PoDocument $next): void {
                    $next->sort_order = $next->sort_order - 1;
                    $next->save();
                });

            Audit::log(
                event: 'document_removed',
                subject: $locked,
                description: "Removed {$summary} from PO {$locked->po_number}",
                old: ['documents' => $summary] + $forgotten['old'],
                new: $forgotten['new'],
                extra: ['document_id' => $document->getKey(), 'sort_order' => $position, 'page_marks_removed' => $forgotten['marks']],
                causer: $actor,
                log: 'po',
            );

            return $paths;
        });

        Storage::disk(self::DISK)->delete($paths);
    }

    /**
     * Moves a document one place up or down among the ACTIVE documents (a voided one keeps its
     * number and is skipped). The two numbers are swapped through a temporary number because
     * (purchase_order_id, sort_order) is unique.
     * The status rule is checked again here, under the PO row lock, for what THIS actor may do
     * (a PO that was verified a second ago refuses the move). The audit text names the PO status.
     *
     * @param  'up'|'down'  $direction
     *
     * @throws ValidationException error key "form"
     */
    public function move(PurchaseOrder $po, PoDocument $document, string $direction, User $actor): void
    {
        DB::transaction(function () use ($po, $document, $direction, $actor): void {
            $locked = $this->lock($po);

            $this->assertAllowed(PoDocumentRule::reorderBlockReason($locked, $actor), 'form');

            $active = PoDocument::query()
                ->where('purchase_order_id', $locked->getKey())
                ->whereNull('delivery_id')
                ->whereNull('termination_request_id')->whereNull('replacement_request_id')
                ->where('status', PoDocumentStatus::Active->value)
                ->orderBy('sort_order')
                ->lockForUpdate()
                ->get()
                ->values();

            $index = $active->search(fn (PoDocument $row) => $row->getKey() === $document->getKey());

            if ($index === false) {
                throw ValidationException::withMessages(['form' => 'That document is not an active document of this PO.']);
            }

            $neighbourIndex = $direction === 'up' ? $index - 1 : $index + 1;
            $neighbour = $neighbourIndex < 0 ? null : $active->get($neighbourIndex);

            if ($neighbour === null) {
                throw ValidationException::withMessages([
                    'form' => $direction === 'up' ? 'This document is already the first one.' : 'This document is already the last one.',
                ]);
            }

            /** @var PoDocument $moving */
            $moving = $active->get($index);
            $movingNumber = $moving->sort_order;
            $neighbourNumber = $neighbour->sort_order;
            $temporary = (int) PoDocument::query()->where('purchase_order_id', $locked->getKey())->max('sort_order') + 1;

            $moving->sort_order = $temporary;
            $moving->save();
            $neighbour->sort_order = $movingNumber;
            $neighbour->save();
            $moving->sort_order = $neighbourNumber;
            $moving->save();

            Audit::log(
                event: 'documents_reordered',
                subject: $locked,
                description: "Moved {$moving->original_name} {$direction} in PO {$locked->po_number} (place ".($index + 1).' to '.($neighbourIndex + 1).') while the PO was '.strtolower($locked->status->label()),
                extra: ['document_id' => $moving->getKey(), 'direction' => $direction, 'po_status' => $locked->status->value],
                causer: $actor,
                log: 'po',
            );
        });
    }

    /**
     * Voids a wrong document with a reason (step 4.3; documents.void, uploaded and escalated POs).
     * The row and its files stay (the originals are never lost); the document leaves the consolidated
     * PDF, and keeps its place number. The caller rebuilds the consolidated PDF afterwards.
     * The last active document cannot be voided: replace it, so a submitted PO is never left empty.
     *
     * @throws ValidationException error key "form"
     */
    public function void(PurchaseOrder $po, PoDocument $document, string $reason, User $actor): void
    {
        DB::transaction(function () use ($po, $document, $reason, $actor): void {
            $locked = $this->lock($po);

            $this->assertAllowed(PoDocumentRule::voidBlockReason($locked), 'form');

            $target = $this->lockActiveDocument($locked, $document);

            $active = PoDocument::query()
                ->where('purchase_order_id', $locked->getKey())
                ->whereNull('delivery_id')
                ->whereNull('termination_request_id')->whereNull('replacement_request_id')
                ->where('status', PoDocumentStatus::Active->value)
                ->count();

            if ($active < 2) {
                throw ValidationException::withMessages([
                    'form' => 'This is the only active document of the PO. Replace it instead, so the PO is never left without documents.',
                ]);
            }

            $reason = trim($reason);
            $summary = "{$target->type->label()}: {$target->original_name}";

            $this->markVoid($target, $reason, $actor);
            // Step 4.8d: a voided file keeps no page marks (the history is in the audit entry below).
            $forgotten = PoDocumentSectionService::forgetFor($locked, $target, $actor, $reason);

            Audit::log(
                event: 'document_voided',
                subject: $locked,
                description: "Voided {$summary} in PO {$locked->po_number}",
                old: ['documents' => $summary] + $forgotten['old'],
                new: $forgotten['new'],
                reason: $reason,
                extra: ['document_id' => $target->getKey(), 'sort_order' => $target->sort_order, 'page_marks_removed' => $forgotten['marks']],
                causer: $actor,
                log: 'po',
            );
        });
    }

    /**
     * Replaces a wrong document: the old one is voided with the reason and the new file takes its place
     * in the page order (the documents after it move up by one number). The new file gets the same
     * type, and goes through the same content checks as an upload. One transaction, one audit entry.
     *
     * @throws ValidationException error key "file" (the new file) or "form" (the rule)
     */
    public function replace(PurchaseOrder $po, PoDocument $document, UploadedFile $file, string $reason, User $actor): PoDocument
    {
        return $this->replaceCore($po, null, $document, $file, $reason, $actor);
    }

    /**
     * Step 5.3: replaces a wrong file of a DELIVERY (same type, same place in the delivery). Allowed while the
     * delivery is for_uploading or complete; a replacement never changes the delivery status, because the type
     * (and so the completeness) stays the same.
     *
     * @throws ValidationException error key "file" (the new file) or "form" (the rule)
     */
    public function replaceForDelivery(Delivery $delivery, PoDocument $document, UploadedFile $file, string $reason, User $actor): PoDocument
    {
        $po = PurchaseOrder::query()->findOrFail($delivery->purchase_order_id);

        return $this->replaceCore($po, $delivery, $document, $file, $reason, $actor);
    }

    private function replaceCore(PurchaseOrder $po, ?Delivery $delivery, PoDocument $document, UploadedFile $file, string $reason, User $actor): PoDocument
    {
        $kind = $this->inspect($file);
        $pdfBytes = $kind === 'pdf' ? null : $this->imageToPdf($file, $kind);
        // Step 4.8e: a single-paper file keeps its paper when replaced, so the new file's pages are counted here.
        $newPages = $delivery === null && $document->type->isSinglePaper() ? $this->countPages($file, $kind) : null;

        $disk = Storage::disk(self::DISK);
        $directory = 'po-documents/'.$po->getKey();
        $name = (string) Str::uuid();
        $written = [];

        try {
            return DB::transaction(function () use ($po, $delivery, $document, $file, $reason, $actor, $kind, $pdfBytes, $newPages, $disk, $directory, $name, &$written): PoDocument {
                $locked = $this->lock($po);
                $lockedDelivery = $delivery === null ? null : $this->lockDelivery($locked, $delivery);

                $this->assertAllowed(
                    $lockedDelivery === null ? PoDocumentRule::replaceBlockReason($locked) : DeliveryDocumentRule::replaceBlockReason($lockedDelivery),
                    'form',
                );

                $old = $this->lockActiveDocument($locked, $document, $lockedDelivery);

                // Make room right after the old document. Highest number first: the unique key on
                // (purchase_order_id, sort_order) never sees two rows with the same number.
                PoDocument::query()
                    ->where('purchase_order_id', $locked->getKey())
                    ->where('sort_order', '>', $old->sort_order)
                    ->orderByDesc('sort_order')
                    ->get()
                    ->each(function (PoDocument $later): void {
                        $later->sort_order = $later->sort_order + 1;
                        $later->save();
                    });

                $new = $this->persist($locked, $file, $old->type, $actor, $kind, $pdfBytes, $disk, $directory, $name, $old->sort_order + 1, $old->delivery_id, $written);

                $reason = trim($reason);
                $oldSummary = "{$old->type->label()}: {$old->original_name}";
                $newSummary = "{$new->type->label()}: {$new->original_name}";

                $this->markVoid($old, $reason, $actor);
                // Step 4.8d: the new file starts unmarked; the old file's page marks are removed.
                // Step 4.8e: except for a single-paper file, whose paper moves to the new file (so its OK stays).
                if ($newPages !== null) {
                    $paper = PoDocumentSection::query()->where('po_document_id', $old->getKey())->value('paper_key');

                    if ($paper !== null) {
                        PoDocumentSectionService::wholeFile($new, $paper, $newPages, $actor);
                    }
                }

                $forgotten = PoDocumentSectionService::forgetFor($locked, $old, $actor, $reason);

                Audit::log(
                    event: 'document_replaced',
                    subject: $lockedDelivery ?? $locked,
                    description: $lockedDelivery === null
                        ? "Replaced {$oldSummary} with {$new->original_name} in PO {$locked->po_number}"
                        : "Replaced {$oldSummary} with {$new->original_name} in delivery {$lockedDelivery->iar_number} of PO {$locked->po_number}",
                    old: ['documents' => $oldSummary] + $forgotten['old'],
                    new: ['documents' => $newSummary] + $forgotten['new'],
                    reason: $reason,
                    extra: ['old_document_id' => $old->getKey(), 'document_id' => $new->getKey(), 'sort_order' => $new->sort_order, 'purchase_order_id' => $locked->getKey(), 'page_marks_removed' => $forgotten['marks']],
                    causer: $actor,
                    log: $lockedDelivery === null ? 'po' : 'delivery',
                );

                return $new;
            });
        } catch (Throwable $e) {
            if ($written !== []) {
                $disk->delete($written);
            }

            throw $e;
        }
    }

    /**
     * Step 5.3: voids ONE file of a delivery with a reason (the row and files stay; its pages leave the combined
     * PDF). Allowed while the delivery is for_uploading or complete. This method does NOT change the delivery
     * status: DeliveryDocumentService::void() wraps it and reopens a complete delivery when a required type is
     * left without a file.
     *
     * @throws ValidationException error key "form"
     */
    public function voidDeliveryDocument(Delivery $delivery, PoDocument $document, string $reason, User $actor): void
    {
        DB::transaction(function () use ($delivery, $document, $reason, $actor): void {
            $locked = $this->lock(PurchaseOrder::query()->findOrFail($delivery->purchase_order_id));
            $lockedDelivery = $this->lockDelivery($locked, $delivery);

            $this->assertAllowed(DeliveryDocumentRule::voidBlockReason($lockedDelivery), 'form');

            $target = $this->lockActiveDocument($locked, $document, $lockedDelivery);
            $reason = trim($reason);
            $summary = "{$target->type->label()}: {$target->original_name}";

            $this->markVoid($target, $reason, $actor);

            Audit::log(
                event: 'document_voided',
                subject: $lockedDelivery,
                description: "Voided {$summary} in delivery {$lockedDelivery->iar_number} of PO {$locked->po_number}",
                old: ['documents' => $summary],
                reason: $reason,
                extra: ['document_id' => $target->getKey(), 'sort_order' => $target->sort_order, 'purchase_order_id' => $locked->getKey()],
                causer: $actor,
                log: 'delivery',
            );
        });
    }

    /**
     * Step 5.3 (decision for a voided delivery): every ACTIVE file of the delivery is marked void with the
     * delivery's reason. The files stay on record; they leave the combined PDF. Called by DeliveryService::void()
     * INSIDE its transaction (PO and delivery rows already locked). One audit entry per delivery, not per file.
     *
     * @return int how many files were voided
     */
    public function voidAllOfDelivery(Delivery $delivery, string $reason, User $actor): int
    {
        $documents = PoDocument::query()
            ->where('delivery_id', $delivery->getKey())
            ->where('status', PoDocumentStatus::Active->value)
            ->lockForUpdate()
            ->get();

        foreach ($documents as $document) {
            $this->markVoid($document, $reason, $actor);
        }

        if ($documents->isNotEmpty()) {
            Audit::log(
                event: 'document_voided',
                subject: $delivery,
                description: "Voided {$documents->count()} file(s) of delivery {$delivery->iar_number} because the delivery was voided",
                old: ['documents' => $documents->map(fn (PoDocument $d) => "{$d->type->label()}: {$d->original_name}")->implode('; ')],
                reason: $reason,
                extra: ['document_ids' => $documents->pluck('id')->all(), 'purchase_order_id' => $delivery->purchase_order_id],
                causer: $actor,
                log: 'delivery',
            );
        }

        return $documents->count();
    }

    /**
     * Step 8.1b: voids ONE file of a termination request with a reason (row and files stay on record). The rule is
     * TerminationRule::voidDocumentBlockReason (while the request is open). PO row locked first, then the request,
     * then the file. Log "po", the PO as subject (so the History tab shows it).
     *
     * @throws ValidationException error key "form"
     */
    public function voidTerminationDocument(PurchaseOrder $po, TerminationRequest $termination, PoDocument $document, string $reason, User $actor): void
    {
        DB::transaction(function () use ($po, $termination, $document, $reason, $actor): void {
            $locked = $this->lock($po);
            $lockedTermination = $this->lockTermination($locked, $termination);

            $this->assertAllowed(TerminationRule::voidDocumentBlockReason($lockedTermination, $locked), 'form');

            $target = PoDocument::query()
                ->whereKey($document->getKey())
                ->where('purchase_order_id', $locked->getKey())
                ->where('termination_request_id', $lockedTermination->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($target->status !== PoDocumentStatus::Active) {
                throw ValidationException::withMessages(['form' => 'That document is already void.']);
            }

            $reason = trim($reason);
            $summary = "{$target->type->label()}: {$target->original_name}";

            $this->markVoid($target, $reason, $actor);

            Audit::log(
                event: 'document_voided',
                subject: $locked,
                description: "Voided {$summary} of termination request #{$lockedTermination->id} in PO {$locked->po_number}",
                old: ['documents' => $summary],
                reason: $reason,
                extra: ['document_id' => $target->getKey(), 'termination_request_id' => $lockedTermination->getKey()],
                causer: $actor,
                log: 'po',
            );
        });
    }

    /**
     * Step 8.2a: voids ONE file of a replacement request with a reason (row and files stay on record). The rule is
     * ReplacementRule::voidDocumentBlockReason. PO row locked first, then the request, then the file. Log "po", the PO as
     * subject (so the History tab shows it).
     *
     * @throws ValidationException error key "form"
     */
    public function voidReplacementDocument(PurchaseOrder $po, ReplacementRequest $replacement, PoDocument $document, string $reason, User $actor): void
    {
        DB::transaction(function () use ($po, $replacement, $document, $reason, $actor): void {
            $locked = $this->lock($po);
            $lockedReplacement = $this->lockReplacement($locked, $replacement);

            $this->assertAllowed(ReplacementRule::voidDocumentBlockReason($lockedReplacement, $locked), 'form');

            $target = PoDocument::query()
                ->whereKey($document->getKey())
                ->where('purchase_order_id', $locked->getKey())
                ->where('replacement_request_id', $lockedReplacement->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($target->status !== PoDocumentStatus::Active) {
                throw ValidationException::withMessages(['form' => 'That document is already void.']);
            }

            $reason = trim($reason);
            $summary = "{$target->type->label()}: {$target->original_name}";

            $this->markVoid($target, $reason, $actor);

            Audit::log(
                event: 'document_voided',
                subject: $locked,
                description: "Voided {$summary} of replacement request #{$lockedReplacement->id} in PO {$locked->po_number}",
                old: ['documents' => $summary],
                reason: $reason,
                extra: ['document_id' => $target->getKey(), 'replacement_request_id' => $lockedReplacement->getKey()],
                causer: $actor,
                log: 'po',
            );
        });
    }

    /** True when the PO has at least one active document (drives the Submit button). */
    public function hasActive(PurchaseOrder $po): bool
    {
        return PoDocument::query()
            ->where('purchase_order_id', $po->getKey())
            ->whereNull('delivery_id')
            ->whereNull('termination_request_id')->whereNull('replacement_request_id')
            ->where('status', PoDocumentStatus::Active->value)
            ->exists();
    }

    /**
     * Streams one stored PDF inline (an image upload is already a PDF here). The caller has
     * already checked the permission and that the document belongs to the PO.
     */
    public function fileResponse(PoDocument $document): StreamedResponse
    {
        $disk = Storage::disk(self::DISK);

        abort_unless($disk->exists($document->stored_path), 404);

        $base = pathinfo($document->original_name, PATHINFO_FILENAME);

        return $disk->response($document->stored_path, ($base !== '' ? $base : 'document').'.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Rows for the Documents tab, in page order: the page index. The page numbers come from OUR records
     * (the scans have no text layer): each document that is IN the combined PDF contributes its page_count,
     * added up in the order PoDocumentOrder gives (the same order PoConsolidatedPdfService merges them).
     * A voided document has no pages. Step 5.3: the PO's own files come first, then each delivery's files; a
     * delivery row carries delivery_id, delivery_iar and delivery_status, and a file that is active but not (yet)
     * in the PDF (delivery_in_pdf = when_complete) shows no pages.
     * If one included document has no page_count yet (a PO from before step 4.3 until its first rebuild),
     * it and the ones after it show no page numbers.
     *
     * Step 4.2c: every row also carries type_key (the stored string), used by the type filter.
     *
     * @param  bool  $includeVoid  false hides voided documents (people who only read the consolidated PDF)
     * @return list<array<string, mixed>>
     */
    public function rowsFor(PurchaseOrder $po, bool $includeVoid = true): array
    {
        $next = 1;

        return PoDocumentOrder::sort(
            PoDocument::query()
                ->where('purchase_order_id', $po->getKey())
                ->whereNull('termination_request_id')->whereNull('replacement_request_id') // step 8.1b: termination files show on the Termination tab only
                ->with(['uploader:id,name', 'delivery:id,status,iar_number'])
                ->get()
        )
            ->map(function (PoDocument $document) use (&$next) {
                $active = $document->status === PoDocumentStatus::Active;
                $from = null;
                $to = null;

                if ($active && $next !== null && PoDocumentOrder::included($document)) {
                    if ($document->page_count === null || $document->page_count < 1) {
                        $next = null;
                    } else {
                        $from = $next;
                        $to = $next + $document->page_count - 1;
                        $next = $to + 1;
                    }
                }

                return [
                    'id' => $document->id,
                    'sort_order' => $document->sort_order,
                    'type' => $document->type->label(),
                    'type_key' => $document->type->value,
                    'original_name' => $document->original_name,
                    'size_bytes' => $document->size_bytes,
                    'status' => $document->status->value,
                    'page_from' => $from,
                    'page_to' => $to,
                    'void_reason' => $active ? null : $document->void_reason,
                    'late_reason' => $active ? $document->late_reason : null,
                    'uploaded_by' => $document->uploader?->name,
                    'uploaded_at' => $document->created_at ? DisplayTime::format($document->created_at) : null,
                    'delivery_id' => $document->delivery_id,
                    'delivery_iar' => $document->delivery?->iar_number,
                    'delivery_status' => $document->delivery?->status->value,
                ];
            })
            ->when(! $includeVoid, fn ($rows) => $rows->filter(fn (array $row) => $row['status'] === PoDocumentStatus::Active->value))
            ->values()
            ->all();
    }

    /**
     * Writes the files of one new document (the PDF, and the uploaded image when there is one) to the
     * private disk and creates its row. Used by upload() and replace(); both run it inside their
     * transaction, and clean up $written themselves when anything fails.
     *
     * @param  'pdf'|'jpg'|'png'  $kind
     * @param  list<string>  $written  collects every path written, so the caller can delete them on failure
     */
    private function persist(
        PurchaseOrder $locked,
        UploadedFile $file,
        PoDocumentType $type,
        User $actor,
        string $kind,
        ?string $pdfBytes,
        Filesystem $disk,
        string $directory,
        string $name,
        int $order,
        ?int $deliveryId,
        array &$written,
        ?int $terminationRequestId = null,
        ?int $replacementRequestId = null,
    ): PoDocument {
        $storedPath = "{$directory}/{$name}.pdf";
        $originalPath = null;
        $written[] = $storedPath;

        if ($pdfBytes === null) {
            $this->stored($disk->putFileAs($directory, $file, "{$name}.pdf"));
        } else {
            $originalPath = "{$directory}/{$name}.{$kind}";
            $written[] = $originalPath;
            $this->stored($disk->put($storedPath, $pdfBytes));
            $this->stored($disk->putFileAs($directory, $file, "{$name}.{$kind}"));
        }

        return PoDocument::create([
            'purchase_order_id' => $locked->getKey(),
            'delivery_id' => $deliveryId,
            'termination_request_id' => $terminationRequestId,
            'replacement_request_id' => $replacementRequestId,
            'type' => $type,
            'original_name' => $this->cleanName($file->getClientOriginalName()),
            'stored_path' => $storedPath,
            'original_path' => $originalPath,
            'mime' => self::MIME[$kind],
            'size_bytes' => (int) $file->getSize(),
            'uploaded_by' => $actor->getKey(),
            'sort_order' => $order,
        ]);
    }

    /** Step 4.8e: pages of a new single-paper file (a photo is one page). Error key "file". */
    private function countPages(UploadedFile $file, string $kind): int
    {
        $pages = $kind === 'pdf' ? Qpdf::pageCount((string) $file->getRealPath()) : 1;

        if ($pages < 1) {
            throw $this->fail('The pages of this PDF could not be counted. Try again, or upload it as one PDF with several papers and mark what is inside.');
        }

        return $pages;
    }

    /**
     * The document, locked, and only if it belongs to this PO and is still active.
     *
     * @throws ValidationException error key "form"
     */
    private function lockActiveDocument(PurchaseOrder $locked, PoDocument $document, ?Delivery $delivery = null): PoDocument
    {
        // A PO-level action never reaches a delivery file, and a delivery-level action never reaches another
        // delivery's or a PO file: the wrong one is simply "not found".
        $query = PoDocument::query()
            ->whereKey($document->getKey())
            ->where('purchase_order_id', $locked->getKey());

        $delivery === null
            ? $query->whereNull('delivery_id')
            : $query->where('delivery_id', $delivery->getKey());

        // Step 8.1b: a termination file is never reached by a PO or delivery action (it has its own void).
        $query->whereNull('termination_request_id')->whereNull('replacement_request_id'); // step 8.2a: and a replacement file

        $target = $query->lockForUpdate()->firstOrFail();

        if ($target->status !== PoDocumentStatus::Active) {
            throw ValidationException::withMessages(['form' => 'That document is already void.']);
        }

        return $target;
    }

    /** status, void_reason, voided_by and voided_at are not mass-assignable on purpose: set here only. */
    private function markVoid(PoDocument $document, string $reason, User $actor): void
    {
        $document->status = PoDocumentStatus::Void;
        $document->void_reason = mb_substr($reason, 0, 500);
        $document->voided_by = $actor->getKey();
        $document->voided_at = now();
        $document->save();
    }

    /**
     * The delivery row, locked (the PO row must already be locked: PO first, then delivery). It must belong to
     * this PO, otherwise "not found". The PO is attached so DeliveryDocumentRule can read it.
     */
    private function lockDelivery(PurchaseOrder $locked, Delivery $delivery): Delivery
    {
        $row = Delivery::query()
            ->whereKey($delivery->getKey())
            ->where('purchase_order_id', $locked->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $row->setRelation('purchaseOrder', $locked);

        return $row;
    }

    /**
     * Step 8.1b: the termination request row, locked (the PO row must already be locked). It must belong to this PO,
     * otherwise "not found".
     */
    private function lockTermination(PurchaseOrder $locked, TerminationRequest $termination): TerminationRequest
    {
        return TerminationRequest::query()
            ->whereKey($termination->getKey())
            ->where('purchase_order_id', $locked->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Step 8.2a: the replacement request row, locked (the PO row must already be locked). It must belong to this PO,
     * otherwise "not found".
     */
    private function lockReplacement(PurchaseOrder $locked, ReplacementRequest $replacement): ReplacementRequest
    {
        return ReplacementRequest::query()
            ->whereKey($replacement->getKey())
            ->where('purchase_order_id', $locked->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** The PO row, locked for the rest of the transaction. */
    private function lock(PurchaseOrder $po): PurchaseOrder
    {
        return PurchaseOrder::query()->whereKey($po->getKey())->lockForUpdate()->firstOrFail();
    }

    /** @throws ValidationException */
    private function assertAllowed(?string $reason, string $key): void
    {
        if ($reason !== null) {
            throw ValidationException::withMessages([$key => $reason]);
        }
    }

    /**
     * Decides what the file really is from its CONTENT (not its name) and, for a
     * PDF, asks qpdf whether it can be read.
     *
     * @return 'pdf'|'jpg'|'png'
     *
     * @throws ValidationException
     */
    private function inspect(UploadedFile $file): string
    {
        $path = (string) $file->getRealPath();
        $head = (string) @file_get_contents($path, false, null, 0, 1024);
        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = array_map('strtolower', (array) config('mms.uploads.allowed_extensions'));

        if ($this->looksLikeHeic($head) || in_array($extension, ['heic', 'heif'], true)) {
            throw $this->fail('iPhone HEIC photos cannot be uploaded. Save or send the photo as JPG (iPhone: Settings > Camera > Formats > Most Compatible), then upload it again.');
        }

        if (! in_array($extension, $allowed, true)) {
            throw $this->typeError($allowed);
        }

        if (str_contains($head, '%PDF-')) {
            $kind = 'pdf';
        } elseif (str_starts_with($head, "\xFF\xD8\xFF")) {
            $kind = 'jpg';
        } elseif (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            $kind = 'png';
        } else {
            throw $this->typeError($allowed);
        }

        $kindExtensions = ['pdf' => ['pdf'], 'jpg' => ['jpg', 'jpeg'], 'png' => ['png']][$kind];

        if (array_intersect($kindExtensions, $allowed) === []) {
            throw $this->typeError($allowed);
        }

        if ($kind === 'pdf') {
            $this->checkPdf($path);
        }

        return $kind;
    }

    /** @throws ValidationException */
    private function checkPdf(string $path): void
    {
        try {
            $exit = Qpdf::check($path);
        } catch (Throwable $e) {
            report($e);

            throw $this->unavailable();
        }

        // 0 = fine, 3 = fine with warnings (real office files give it), 2 = damaged or password-protected.
        if ($exit === 0 || $exit === 3) {
            return;
        }

        if ($exit === 2) {
            throw $this->fail('The file is damaged or password-protected. Rescan it or remove the password.');
        }

        report(new RuntimeException("qpdf --check returned exit code {$exit}."));

        throw $this->unavailable();
    }

    /**
     * @param  'jpg'|'png'  $kind
     *
     * @throws ValidationException
     */
    private function imageToPdf(UploadedFile $file, string $kind): string
    {
        $path = (string) $file->getRealPath();
        $info = @getimagesize($path);
        $expected = $kind === 'png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;

        if ($info === false || $info[2] !== $expected) {
            throw $this->fail('This image could not be read. Save it again as a normal JPG or PNG, then upload it again.');
        }

        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw $this->fail('This image is too large (too many pixels). Reduce its size or take the photo at a lower setting, then upload it again.');
        }

        if ($kind === 'png' && ImagePdf::isInterlacedPng($path)) {
            throw $this->fail('This PNG is interlaced and cannot be used. Save it again as a normal PNG or as a JPG, then upload it again.');
        }

        try {
            return ImagePdf::fromFile($path, $kind, $info[0], $info[1]);
        } catch (Exception) {
            throw $this->fail('This image could not be turned into a PDF page. Save it again as a normal JPG or PNG, then upload it again.');
        }
    }

    private function looksLikeHeic(string $head): bool
    {
        return substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), self::HEIC_BRANDS, true);
    }

    /** @param list<string> $allowed */
    private function typeError(array $allowed): ValidationException
    {
        $names = array_values(array_unique(array_map('strtoupper', $allowed)));
        $last = array_pop($names);
        $list = $names === [] ? (string) $last : implode(', ', $names).' and '.$last;

        return $this->fail("Only {$list} files can be uploaded. Check that the file is a real PDF, JPG or PNG.");
    }

    private function unavailable(): ValidationException
    {
        return $this->fail('The PDF could not be checked because the PDF tool (qpdf) is not working on the server. Please tell IT.');
    }

    private function fail(string $message): ValidationException
    {
        return ValidationException::withMessages(['file' => $message]);
    }

    /** A failed disk write returns false (the disk is set not to throw). */
    private function stored(string|bool $result): void
    {
        if ($result === false) {
            throw new RuntimeException('The file could not be saved on the server.');
        }
    }

    /** The name is only shown on screen, never used as a path. Strips folders and control characters. */
    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);

        return mb_substr(trim($name) !== '' ? trim($name) : 'file', 0, 255);
    }
}