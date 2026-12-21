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
 * never rebuilt, the file type is never changed, and a checklist mark is never changed by saving page marks (only the
 * separate "mark found papers OK" action writes marks, through PoChecklistService so its rules and audit apply).
 *
 * Which files: the PO's own active files (no delivery, termination or replacement file) with 2 or more pages.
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
     * not in the editor (hidden by a form change, or a line marked N/A later) are kept. Returns the number of papers whose
     * pages changed; 0 writes nothing (no audit entry).
     *
     * @param  array<string, string|null>  $pages
     *
     * @throws ValidationException
     */
    public function save(PurchaseOrder $purchaseOrder, PoDocument $document, array $pages, ?string $reason, User $actor): int
    {
        return DB::transaction(function () use ($purchaseOrder, $document, $pages, $reason, $actor): int {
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

            if ($total < 2) {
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

            foreach ($pages as $key => $text) {
                $key = (string) $key;

                if (! array_key_exists($key, $editor)) {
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
            $existing = PoDocumentSection::query()->where('po_document_id', $target->getKey())->orderBy('from_page')->get();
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

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $before = [];
            $after = [];

            foreach ($parsed as $key => $ranges) {
                $old = PageRanges::format(PageRanges::normalize($existing->where('paper_key', $key)->map(fn (PoDocumentSection $s) => [$s->from_page, $s->to_page])->values()->all()));
                $new = PageRanges::format($ranges);

                if ($old === $new) {
                    continue;
                }

                $name = $editor[$key];

                if ($old !== '') {
                    $before[$name] = "pages {$old}";
                }

                $after[$name] = $new === '' ? '(cleared)' : "pages {$new}";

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
                return 0;
            }

            Audit::log(
                event: 'po_document_sections_saved',
                subject: $po,
                description: "Marked what is inside {$target->original_name} of PO {$po->po_number}",
                old: $before === [] ? [] : ['pages' => $this->flat($before)],
                new: ['pages' => $this->flat($after)],
                reason: $reason === '' ? null : $reason,
                extra: ['document_id' => $target->getKey()],
                causer: $actor,
                log: 'po',
            );

            return count($after);
        });
    }

    /**
     * "Mark the papers found in this bundle as OK": only lines of this PO's form that have pages and NO mark yet. It goes
     * through PoChecklistService::save(), so the side (Procurement or Reviewer), the reason after Verified and the audit entry
     * are exactly those of a normal checklist save. Returns how many papers were marked.
     *
     * @throws ValidationException
     */
    public function markFound(PurchaseOrder $po, ?string $reason, User $actor): int
    {
        abort_if($this->checklist->side($po, $actor) === null, 403);

        $form = PoChecklistForm::resolve($po);
        $marks = $this->marks($po);

        $withPages = PoDocumentSection::query()
            ->whereIn('po_document_id', PoDocument::query()
                ->where('purchase_order_id', $po->getKey())
                ->where('status', PoDocumentStatus::Active->value)
                ->whereNull('delivery_id')->whereNull('termination_request_id')->whereNull('replacement_request_id')
                ->select('id'))
            ->pluck('paper_key')
            ->unique()
            ->all();

        $todo = [];

        foreach ($form['items'] as $item) {
            if (in_array($item['key'], $withPages, true) && $marks->get($item['key'])?->finalState() === null) {
                $todo[] = ['key' => $item['key'], 'state' => 'ok'];
            }
        }

        if ($todo === []) {
            return 0;
        }

        $this->checklist->save($po, $todo, $reason, $actor);

        return count($todo);
    }

    /** Deletes every page mark of a file (void, replace, remove). Returns how many marks were removed. */
    public static function forgetFor(PoDocument $document): int
    {
        return PoDocumentSection::query()->where('po_document_id', $document->getKey())->delete();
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
