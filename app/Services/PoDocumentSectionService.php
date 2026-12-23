<?php

namespace App\Services;

use App\Enums\PoDocumentStatus;
use App\Models\PoChecklistItem;
use App\Models\PoDocument;
use App\Models\PoDocumentSection;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Audit;
use App\Support\PageRanges;
use App\Support\PoChecklistForm;
use App\Support\Qpdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Step 4.8d: "what is inside this file". Information about a PO file only: the PDF is never changed, the combined PDF is
 * never rebuilt and the file type is never changed.
 * Step 4.8e: saving page marks marks a paper OK when it has no mark yet, and takes such an OK back when its pages go away.
 * PoChecklistService writes those marks (same side, same reason rule); they are part of the same audit entry.
 *
 * Which files: the PO's own active files (no delivery, termination or replacement file) with 2 or more pages.
 * Step 4.8e: a single-paper file (PoDocumentType::isSinglePaper) has one paper over all its pages, 1 page or more; saving
 * it here is "Change paper".
 * Who may mark and when: the same people as the checklist (PoChecklistService::side()), so no new permission. After the
 * PO is verified a reason is needed, as for the checklist. Marking never blocks any other action.
 */
class PoDocumentSectionService
{
    public function __construct(private readonly PoChecklistService $checklist) {}

    /** Whether this file can carry page marks (before looking at its page count). */
    public static function eligible(PoDocument $document): bool
    {
        return $document->status === PoDocumentStatus::Active
            && $document->delivery_id === null
            && $document->termination_request_id === null
            && $document->replacement_request_id === null;
    }

    /**
     * Everything the Documents tab needs: the editor lines, each file's marks, the contents per paper (for the "Go to page"
     * buttons of the checklist) and how many papers "mark found papers OK" would change.
     *
     * @param  list<array<string, mixed>>  $rows  the page index rows (PoDocumentService::rowsFor) for page_from
     * @param  array{exists: bool, stale: bool}  $consolidated
     * @return array<string, mixed>
     */
    public function data(PurchaseOrder $po, ?User $user, array $rows, array $consolidated): array
    {
        $side = $this->checklist->side($po, $user);
        $form = PoChecklistForm::resolve($po);
        $marks = $this->marks($po);
        $labels = $this->labels($form, $marks);
        $lines = $this->editorLines($form, $marks);
        $start = collect($rows)->keyBy('id');
        $hintPages = (int) config('mms.documents.contents_hint_pages', 10);
        $canJump = (bool) $consolidated['exists'];

        $documents = PoDocument::query()
            ->where('purchase_order_id', $po->getKey())
            ->where('status', PoDocumentStatus::Active->value)
            ->whereNull('delivery_id')->whereNull('termination_request_id')->whereNull('replacement_request_id')
            ->with('sections')
            ->orderBy('sort_order')
            ->get()
            ->filter(fn (PoDocument $d) => ($d->page_count ?? 0) >= 2 || $d->sections->isNotEmpty());

        $files = [];
        $byPaper = [];
        $found = [];

        foreach ($documents as $document) {
            $first = data_get($start->get($document->id), 'page_from');
            $sections = $document->sections->sortBy('from_page')->values();
            $covered = [];
            $texts = [];
            $items = [];

            foreach ($sections as $section) {
                $combined = $canJump && $first !== null ? $first + $section->from_page - 1 : null;
                $entry = [
                    'paper_key' => $section->paper_key,
                    'label' => $section->paper_key === PoDocumentSection::OTHER ? 'Other papers' : ($labels[$section->paper_key] ?? Str::headline($section->paper_key)),
                    'from' => $section->from_page,
                    'to' => $section->to_page,
                    'combined_from' => $combined,
                ];
                $items[] = $entry;
                $texts[$section->paper_key][] = [$section->from_page, $section->to_page];
                array_push($covered, ...PageRanges::pages([[$section->from_page, $section->to_page]]));
                $byPaper[$section->paper_key][] = $entry + ['file_id' => $document->id, 'file_name' => $document->original_name];
                $found[$section->paper_key] = true;
            }

            $total = (int) ($document->page_count ?? 0);

            $files[] = [
                'single' => $document->type->isSinglePaper(),
                'paper_key' => $sections->first()?->paper_key,
                'id' => $document->id,
                'name' => $document->original_name,
                'pages' => $total,
                'combined_from' => $canJump ? $first : null,
                'sections' => $items,
                'texts' => collect($texts)->map(fn (array $ranges) => PageRanges::format(PageRanges::normalize($ranges)))->all(),
                'unmarked' => $total > 0 ? PageRanges::format(PageRanges::gaps($covered, $total)) : '',
                'hint' => $side !== null && $total > $hintPages && $sections->isEmpty(),
            ];
        }

        // How many unmarked papers "mark found papers OK" would change: a line of THIS form, with pages, and no mark yet.
        $wouldMark = array_values(array_filter(
            array_column($form['items'], 'key'),
            fn (string $key) => isset($found[$key]) && ($marks->get($key)?->finalState() === null),
        ));

        return [
            'can_edit' => $side !== null,
            'needs_reason' => $this->checklist->needsReason($po),
            'stale' => (bool) $consolidated['stale'],
            'lines' => $lines,
            'files' => $files,
            'by_paper' => $byPaper,
            'would_mark' => count($wouldMark),
        ];
    }

    /**
     * Saves ALL page marks of one file for the papers in $pages (paper key => text such as "1-3, 9"). Marks of a paper that is
     * not in the editor (hidden by a form change, or a line marked N/A later) are kept. "papers" is the number of papers whose
     * pages changed (0 writes nothing, no audit entry); "marked" / "cleared" are the checklist marks changed with them.
     *
     * @param  array<string, string|null>  $pages
     * @return array{papers: int, marked: int, cleared: int}
     *
     * @throws ValidationException
     */
    public function save(PurchaseOrder $purchaseOrder, PoDocument $document, array $pages, ?string $reason, User $actor): array
    {
        return DB::transaction(function () use ($purchaseOrder, $document, $pages, $reason, $actor): array {
            $po = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->firstOrFail();
            abort_if($this->checklist->side($po, $actor) === null, 403);

            $target = PoDocument::query()
                ->whereKey($document->getKey())
                ->where('purchase_order_id', $po->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! self::eligible($target)) {
                throw ValidationException::withMessages(['form' => 'Only the active files of the PO itself can be marked.']);
            }

            $total = $this->pageCount($target);
            $single = $target->type->isSinglePaper();

            if ($total < ($single ? 1 : 2)) {
                throw ValidationException::withMessages(['form' => 'Only a file of 2 or more pages can be marked.']);
            }

            $reason = trim((string) $reason);
            $min = (int) config('mms.review.checklist_reason_min', 5);

            if ($this->checklist->needsReason($po) && mb_strlen($reason) < $min) {
                throw ValidationException::withMessages(['reason' => "This PO is already verified. Say why the page marks change (at least {$min} characters)."]);
            }

            $form = PoChecklistForm::resolve($po);
            $marks = $this->marks($po);
            $labels = $this->labels($form, $marks);
            $editor = collect($this->editorLines($form, $marks))->pluck('label', 'key')->all();

            $parsed = [];
            $errors = [];
            $existing = PoDocumentSection::query()->where('po_document_id', $target->getKey())->orderBy('from_page')->get();

            foreach ($pages as $key => $text) {
                $key = (string) $key;

                // Clearing a paper this file already holds is always allowed (a paper of another form, or one now N/A).
                if (! array_key_exists($key, $editor) && ! (trim((string) $text) === '' && $existing->contains('paper_key', $key))) {
                    $errors["pages.{$key}"] = 'This paper is not in the list.';

                    continue;
                }

                try {
                    $ranges = PageRanges::parse((string) $text);
                } catch (InvalidArgumentException $e) {
                    $errors["pages.{$key}"] = $e->getMessage();

                    continue;
                }

                foreach ($ranges as [$from, $to]) {
                    if ($to > $total) {
                        $errors["pages.{$key}"] = "Page {$to} is outside this file. It has {$total} pages.";

                        continue 2;
                    }
                }

                $parsed[$key] = $ranges;
            }

            // A paper that is in the editor but was not sent keeps its pages (nothing is cleared by leaving it out).
            $kept = $existing->filter(fn (PoDocumentSection $s) => ! array_key_exists($s->paper_key, $parsed));

            // No page may belong to two papers.
            $owner = [];

            foreach ($kept as $section) {
                foreach (PageRanges::pages([[$section->from_page, $section->to_page]]) as $page) {
                    $owner[$page] = $section->paper_key;
                }
            }

            foreach ($parsed as $key => $ranges) {
                foreach (PageRanges::pages($ranges) as $page) {
                    if (isset($owner[$page]) && $owner[$page] !== $key) {
                        $other = $owner[$page] === PoDocumentSection::OTHER ? 'Other papers' : ($labels[$owner[$page]] ?? Str::headline($owner[$page]));
                        $errors["pages.{$key}"] ??= "Page {$page} is also given to \"{$other}\". A page can belong to one paper only.";

                        continue 2;
                    }

                    $owner[$page] = $key;
                }
            }

            // A single-paper file always holds exactly one paper (remove the file to take the paper away).
            if ($errors === [] && $single) {
                $holds = $kept->pluck('paper_key')->merge(array_keys(array_filter($parsed)))->unique()->count();

                if ($holds !== 1) {
                    $errors['form'] = 'A single-paper file holds one paper. Pick one paper.';
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $before = [];
            $after = [];
            $changedKeys = [];

            foreach ($parsed as $key => $ranges) {
                $old = PageRanges::format(PageRanges::normalize($existing->where('paper_key', $key)->map(fn (PoDocumentSection $s) => [$s->from_page, $s->to_page])->values()->all()));
                $new = PageRanges::format($ranges);

                if ($old === $new) {
                    continue;
                }

                $name = $editor[$key] ?? $labels[$key] ?? Str::headline($key);

                if ($old !== '') {
                    $before[$name] = "pages {$old}";
                }

                $after[$name] = $new === '' ? '(cleared)' : "pages {$new}";
                $changedKeys[] = $key;

                PoDocumentSection::query()->where('po_document_id', $target->getKey())->where('paper_key', $key)->delete();

                foreach ($ranges as [$from, $to]) {
                    (new PoDocumentSection)->forceFill([
                        'po_document_id' => $target->getKey(),
                        'paper_key' => $key,
                        'from_page' => $from,
                        'to_page' => $to,
                        'created_by' => $actor->getKey(),
                    ])->save();
                }
            }

            if ($after === []) {
                return ['papers' => 0, 'marked' => 0, 'cleared' => 0];
            }

            $checklist = $this->checklist->syncFromPages($po, $changedKeys, $actor, $reason);

            Audit::log(
                event: 'po_document_sections_saved',
                subject: $po,
                description: "Marked what is inside {$target->original_name} of PO {$po->po_number}",
                old: ($before === [] ? [] : ['pages' => $this->flat($before)]) + $checklist['old'],
                new: ['pages' => $this->flat($after)] + $checklist['new'],
                reason: $reason === '' ? null : $reason,
                extra: ['document_id' => $target->getKey()],
                causer: $actor,
                log: 'po',
            );

            return ['papers' => count($after), 'marked' => $checklist['marked'], 'cleared' => $checklist['cleared']];
        });
    }

    /**
     * "Mark the papers found in this bundle as OK": only lines of this PO's form that have pages and NO mark yet (pages
     * marked before step 4.8e, or after picking another form). Returns how many papers were marked.
     *
     * @throws ValidationException
     */
    public function markFound(PurchaseOrder $po, ?string $reason, User $actor): int
    {
        abort_if($this->checklist->side($po, $actor) === null, 403);

        $marks = $this->marks($po);
        $withPages = self::papersWithPages($po);

        $todo = array_values(array_filter(
            array_column(PoChecklistForm::resolve($po)['items'], 'key'),
            fn (string $key) => in_array($key, $withPages, true) && $marks->get($key)?->finalState() === null,
        ));

        return $todo === [] ? 0 : $this->checklist->markFromPages($po, $todo, $reason, $actor);
    }

    /** @return array<string, string> The papers a single-paper upload may be (the form's lines, without N/A). */
    public static function paperChoices(PurchaseOrder $po): array
    {
        $na = PoChecklistItem::query()->where('purchase_order_id', $po->getKey())->get()
            ->filter(fn (PoChecklistItem $row) => $row->finalState() === 'na')
            ->pluck('item_key')
            ->all();

        return collect(PoChecklistForm::resolve($po)['items'])
            ->reject(fn (array $item) => in_array($item['key'], $na, true))
            ->pluck('label', 'key')
            ->all();
    }

    /** Step 4.8e: says that every page of a single-paper file is $paperKey. The caller syncs the checklist. */
    public static function wholeFile(PoDocument $document, string $paperKey, int $pages, User $actor): void
    {
        $document->forceFill(['page_count' => $pages])->save();

        (new PoDocumentSection)->forceFill([
            'po_document_id' => $document->getKey(),
            'paper_key' => $paperKey,
            'from_page' => 1,
            'to_page' => $pages,
            'created_by' => $actor->getKey(),
        ])->save();
    }

    /** @return list<string> The paper keys that have pages in an active file of the PO itself. */
    public static function papersWithPages(PurchaseOrder $po): array
    {
        return PoDocumentSection::query()
            ->whereIn('po_document_id', PoDocument::query()
                ->where('purchase_order_id', $po->getKey())
                ->where('status', PoDocumentStatus::Active->value)
                ->whereNull('delivery_id')->whereNull('termination_request_id')->whereNull('replacement_request_id')
                ->select('id'))
            ->pluck('paper_key')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Deletes every page mark of a file that is being voided, replaced or removed, and takes back the checklist OKs that
     * came only from them. Call it inside the caller's transaction, with the PO locked, AFTER the file is voided (or just
     * before it is deleted). "old" / "new" go into the caller's audit entry.
     *
     * @return array{marks: int, old: array<string, string>, new: array<string, string>}
     */
    public static function forgetFor(PurchaseOrder $po, PoDocument $document, User $actor, ?string $reason = null): array
    {
        $query = PoDocumentSection::query()->where('po_document_id', $document->getKey());
        $keys = (clone $query)->pluck('paper_key')->unique()->values()->all();
        $count = $query->delete();

        $checklist = app(PoChecklistService::class)->syncFromPages($po, $keys, $actor, $reason, mayMark: false);

        return ['marks' => $count, 'old' => $checklist['old'], 'new' => $checklist['new']];
    }

    /** Pages of the file: the stored count, or read once with qpdf (a PO from before step 4.3). */
    private function pageCount(PoDocument $document): int
    {
        if (($document->page_count ?? 0) >= 1) {
            return (int) $document->page_count;
        }

        $count = Qpdf::pageCount(Storage::disk(PoDocumentService::DISK)->path($document->stored_path));

        if ($count >= 1) {
            // Not mass-assignable on purpose (see PoDocument): this is the one place besides the combined PDF builder.
            $document->forceFill(['page_count' => $count])->save();
        }

        return $count;
    }

    /** @return Collection<string, PoChecklistItem> */
    private function marks(PurchaseOrder $po): Collection
    {
        return PoChecklistItem::query()->where('purchase_order_id', $po->getKey())->get()->keyBy('item_key');
    }

    /**
     * The editor lines: the form's papers in form order, a paper marked N/A left out, then "Other papers".
     *
     * @param  array<string, mixed>  $form
     * @param  Collection<string, PoChecklistItem>  $marks
     * @return list<array{key: string, label: string}>
     */
    private function editorLines(array $form, Collection $marks): array
    {
        $lines = [];

        foreach ($form['items'] as $item) {
            if ($marks->get($item['key'])?->finalState() === 'na') {
                continue;
            }

            $lines[] = ['key' => $item['key'], 'label' => $item['label']];
        }

        $lines[] = ['key' => PoDocumentSection::OTHER, 'label' => 'Other papers'];

        return $lines;
    }

    /**
     * Labels for any paper key: this form's lines first, then the label saved with a mark (a paper of another form).
     *
     * @param  array<string, mixed>  $form
     * @param  Collection<string, PoChecklistItem>  $marks
     * @return array<string, string>
     */
    private function labels(array $form, Collection $marks): array
    {
        $labels = $marks->map(fn (PoChecklistItem $row) => (string) $row->label)->filter()->all();

        foreach ($form['items'] as $item) {
            $labels[$item['key']] = $item['label'];
        }

        return $labels;
    }

    /** @param  array<string, string>  $map */
    private function flat(array $map): string
    {
        return implode('; ', array_map(fn (string $label, string $value) => "{$label}: {$value}", array_keys($map), $map));
    }
}
