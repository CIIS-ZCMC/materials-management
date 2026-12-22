<?php

use App\Enums\PoDocumentType;
use App\Models\PoChecklistItem;
use App\Models\PoDocument;
use App\Models\PoDocumentSection;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\PoDocumentSectionService;
use App\Services\PoDocumentService;
use App\Support\PageRanges;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 4.8d: mark what is inside a file (page marks per paper of the Procurement checklist). Helper names start with
| "bundle_". qpdf is faked: marking never calls it (one test proves it).
| Papers used below are keys of the Small Value / Emergency list (Rev 3): purchase_order, burs_obr, noa_signed.
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake();
    config(['mms.pdf.qpdf_path' => 'qpdf-for-tests']);
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function bundle_user(string $role, ?string $preset = null): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    if ($preset !== null) {
        $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
    }

    return $user;
}

function bundle_procurement(): User
{
    return bundle_user('Procurement');
}

function bundle_reviewer(): User
{
    return bundle_user('MMS Staff', 'po-reviewer');
}

function bundle_reader(): User
{
    return bundle_user('MMS Staff');
}

function bundle_po(string $status = 'draft'): PurchaseOrder
{
    return PurchaseOrder::factory()->create([
        'mode_of_procurement' => 'Nego. Proc. - Emergency Cases',
        'po_date' => '2026-10-08',
        'status' => $status,
    ]);
}

function bundle_doc(PurchaseOrder $po, int $pages, int $order = 1, string $name = 'bundle.pdf', array $extra = []): PoDocument
{
    $stored = "po-documents/{$po->id}/".Str::uuid().'.pdf';
    Storage::disk('local')->put($stored, "%PDF-1.4\n%%EOF\n");

    $document = PoDocument::create([
        'purchase_order_id' => $po->id,
        'type' => PoDocumentType::PoBundle,
        'original_name' => $name,
        'stored_path' => $stored,
        'original_path' => null,
        'mime' => 'application/pdf',
        'size_bytes' => 1000,
        'uploaded_by' => User::factory()->create()->id,
        'sort_order' => $order,
    ] + $extra);
    $document->forceFill(['page_count' => $pages])->save();

    return $document;
}

/** Page marks as they were saved before step 4.8e: written directly, so no checklist mark comes with them. */
function bundle_old_marks(PoDocument $document, array $pages): void
{
    foreach ($pages as $key => $page) {
        (new PoDocumentSection)->forceFill(['po_document_id' => $document->id, 'paper_key' => $key, 'from_page' => $page, 'to_page' => $page])->save();
    }
}

/** @param  array<string, string|null>  $pages */
function bundle_save(User $user, PurchaseOrder $po, PoDocument $document, array $pages, ?string $reason = null)
{
    return test()->actingAs($user)->put("/purchase-orders/{$po->id}/documents/{$document->id}/sections", ['pages' => $pages, 'reason' => $reason]);
}

function bundle_found(User $user, PurchaseOrder $po, ?string $reason = null)
{
    return test()->actingAs($user)->post("/purchase-orders/{$po->id}/checklist/found", ['reason' => $reason]);
}

function bundle_ranges(PoDocument $document, string $key): string
{
    return PageRanges::format(PageRanges::normalize(
        PoDocumentSection::query()->where('po_document_id', $document->id)->where('paper_key', $key)->get()
            ->map(fn (PoDocumentSection $s) => [$s->from_page, $s->to_page])->values()->all(),
    ));
}

it('parses page ranges typed in any common way', function () {
    expect(PageRanges::format(PageRanges::parse('1-3, 9')))->toBe('1-3, 9')
        ->and(PageRanges::format(PageRanges::parse('9, 2, 4-6')))->toBe('2, 4-6, 9')
        ->and(PageRanges::format(PageRanges::parse('4 - 6')))->toBe('4-6')
        ->and(PageRanges::format(PageRanges::parse("4\u{2013}6")))->toBe('4-6')
        ->and(PageRanges::format(PageRanges::parse('4 to 6; p. 9')))->toBe('4-6, 9')
        ->and(PageRanges::format(PageRanges::parse('1-3, 4')))->toBe('1-4')
        ->and(PageRanges::format(PageRanges::parse('1-5, 2-3')))->toBe('1-5')
        ->and(PageRanges::parse('  '))->toBe([]);

    foreach (['6-4', 'abc', '0', '1-', '1,,x', '123456'] as $bad) {
        expect(fn () => PageRanges::parse($bad))->toThrow(InvalidArgumentException::class);
    }

    expect(PageRanges::format(PageRanges::gaps([1, 2, 3, 4, 5, 6, 9, 10], 15)))->toBe('7-8, 11-15');
});

it('saves the pages of each paper, sorted, and audits the save', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 20);

    bundle_save(bundle_procurement(), $po, $doc, ['noa_signed' => '9-10', 'purchase_order' => '4-6, 1', 'burs_obr' => ''])->assertSessionHasNoErrors();

    expect(bundle_ranges($doc, 'purchase_order'))->toBe('1, 4-6')
        ->and(bundle_ranges($doc, 'noa_signed'))->toBe('9-10')
        ->and(PoDocumentSection::query()->where('po_document_id', $doc->id)->where('paper_key', 'burs_obr')->count())->toBe(0)
        ->and(PoDocumentSection::query()->where('po_document_id', $doc->id)->orderBy('from_page')->pluck('from_page')->all())->toBe([1, 4, 9]);

    $entry = Activity::query()->where('event', 'po_document_sections_saved')->latest('id')->first();

    expect($entry)->not->toBeNull()->and($entry->log_name)->toBe('po');
});

it('lets one paper sit in two places of the same file', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 12);

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '2, 9-10'])->assertSessionHasNoErrors();

    expect(PoDocumentSection::query()->where('po_document_id', $doc->id)->where('paper_key', 'purchase_order')->count())->toBe(2);
});

it('refuses a page that belongs to two papers', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 12);

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-4', 'noa_signed' => '4-5'])->assertSessionHasErrors('pages.noa_signed');

    expect(PoDocumentSection::query()->count())->toBe(0);

    // ... also against a paper saved earlier and not sent now.
    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-4'])->assertSessionHasNoErrors();
    bundle_save(bundle_procurement(), $po, $doc, ['noa_signed' => '3'])->assertSessionHasErrors('pages.noa_signed');

    expect(bundle_ranges($doc, 'purchase_order'))->toBe('1-4')->and(bundle_ranges($doc, 'noa_signed'))->toBe('');
});

it('refuses a page outside the file and a range that is not a range', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 8);

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '7-9'])->assertSessionHasErrors('pages.purchase_order');
    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '6-4'])->assertSessionHasErrors('pages.purchase_order');
    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => 'three'])->assertSessionHasErrors('pages.purchase_order');
    bundle_save(bundle_procurement(), $po, $doc, ['not_a_paper' => '1'])->assertSessionHasErrors('pages.not_a_paper');

    expect(PoDocumentSection::query()->count())->toBe(0);
});

it('clears a paper when its box is emptied, and leaves papers that were not sent', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 12);

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-2', 'noa_signed' => '5'])->assertSessionHasNoErrors();
    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => ''])->assertSessionHasNoErrors();

    expect(bundle_ranges($doc, 'purchase_order'))->toBe('')->and(bundle_ranges($doc, 'noa_signed'))->toBe('5');
});

it('writes nothing and no audit entry when nothing changed', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 12);

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-2'])->assertSessionHasNoErrors();
    $before = Activity::query()->where('event', 'po_document_sections_saved')->count();

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-2'])->assertSessionHasNoErrors();

    expect(Activity::query()->where('event', 'po_document_sections_saved')->count())->toBe($before);
});

it('keeps the marks of a paper the editor does not list (another form, or a line marked N/A)', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 12);
    // A mark for a paper of another form (hidden), written as if the form had been changed.
    (new PoDocumentSection)->forceFill(['po_document_id' => $doc->id, 'paper_key' => 'paper_of_another_form', 'from_page' => 7, 'to_page' => 8])->save();

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-2'])->assertSessionHasNoErrors();

    expect(bundle_ranges($doc, 'paper_of_another_form'))->toBe('7-8');

    // Its pages still count: another paper cannot take them.
    bundle_save(bundle_procurement(), $po, $doc, ['noa_signed' => '8'])->assertSessionHasErrors('pages.noa_signed');
});

it('sends the editor lines without N/A papers, the unmarked pages and a marked file', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 15);
    (new PoChecklistItem)->forceFill(['purchase_order_id' => $po->id, 'item_key' => 'burs_obr', 'label' => 'BUR/OBR', 'state' => 'na', 'set_by' => bundle_procurement()->id, 'set_at' => now()])->save();
    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-6', 'noa_signed' => '9-10'])->assertSessionHasNoErrors();

    $this->actingAs(bundle_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.can_edit', true)
        ->where('purchaseOrder.documents.sections.files.0.unmarked', '7-8, 11-15')
        ->where('purchaseOrder.documents.sections.files.0.texts.purchase_order', '1-6')
        ->where('purchaseOrder.documents.sections.files.0.hint', false)
        ->where('purchaseOrder.documents.sections.lines.0.key', 'purchase_order')
        ->where('purchaseOrder.documents.sections.lines', fn ($lines) => ! collect($lines)->pluck('key')->contains('burs_obr')
            && collect($lines)->pluck('key')->last() === 'other'));
});

it('shows the hint only above the threshold, without marks, and only to people who may mark', function () {
    $po = bundle_po();
    $long = bundle_doc($po, 11, 1, 'long.pdf');
    $edge = bundle_doc($po, 10, 2, 'edge.pdf');

    $this->actingAs(bundle_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.files.0.hint', true)
        ->where('purchaseOrder.documents.sections.files.1.hint', false));

    $this->actingAs(bundle_reader())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.can_edit', false)
        ->where('purchaseOrder.documents.sections.files.0.hint', false));

    bundle_save(bundle_procurement(), $po, $long, ['purchase_order' => '1-3'])->assertSessionHasNoErrors();

    $this->actingAs(bundle_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.files.0.hint', false));

    config(['mms.documents.contents_hint_pages' => 5]);

    $this->actingAs(bundle_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.files.1.hint', true));
});

it('derives the page in the combined PDF from the file\'s place, never stores it', function () {
    $po = bundle_po();
    $po->forceFill(['consolidated_path' => 'po-documents/x/consolidated.pdf', 'consolidated_pages' => 15, 'consolidated_built_at' => now()])->save();
    bundle_doc($po, 3, 1, 'first.pdf');
    $second = bundle_doc($po, 12, 2, 'second.pdf');

    bundle_save(bundle_procurement(), $po, $second, ['noa_signed' => '4-5'])->assertSessionHasNoErrors();

    // first.pdf has pages 1-3 of the combined PDF, second.pdf starts at 4: its page 4 is page 7 there.
    $this->actingAs(bundle_procurement())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.files.1.id', $second->id)
        ->where('purchaseOrder.documents.sections.files.1.combined_from', 4)
        ->where('purchaseOrder.documents.sections.files.1.sections.0.combined_from', 7)
        ->where('purchaseOrder.documents.sections.by_paper.noa_signed.0.combined_from', 7)
        ->where('purchaseOrder.documents.sections.by_paper.noa_signed.0.file_name', 'second.pdf'));

    expect(PoDocumentSection::query()->first()->getAttributes())->not->toHaveKey('combined_from');
});

it('does not rebuild the combined PDF, change the file or run qpdf when marking', function () {
    $po = bundle_po();
    $po->forceFill(['consolidated_path' => 'po-documents/x/consolidated.pdf', 'consolidated_pages' => 12])->save();
    $doc = bundle_doc($po, 12);
    $type = $doc->type;
    $stored = $doc->stored_path;

    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-3'])->assertSessionHasNoErrors();

    Process::assertNothingRan();

    expect($po->fresh()->consolidated_path)->toBe('po-documents/x/consolidated.pdf')
        ->and($doc->fresh()->type)->toBe($type)
        ->and($doc->fresh()->stored_path)->toBe($stored);
});


it('marks found papers OK only where there is no mark yet, and says how many', function () {
    $po = bundle_po();
    $doc = bundle_doc($po, 12);
    $user = bundle_procurement();
    (new PoChecklistItem)->forceFill(['purchase_order_id' => $po->id, 'item_key' => 'burs_obr', 'label' => 'BUR/OBR', 'state' => 'missing', 'set_by' => $user->id, 'set_at' => now()])->save();
    bundle_old_marks($doc, ['purchase_order' => 1, 'burs_obr' => 4, 'noa_signed' => 5]);

    $this->actingAs($user)->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.would_mark', 2));

    bundle_found($user, $po)->assertSessionHasNoErrors();

    $rows = PoChecklistItem::query()->where('purchase_order_id', $po->id)->pluck('state', 'item_key')->all();

    expect($rows)->toHaveCount(3)
        ->and($rows['burs_obr'])->toBe('missing')
        ->and($rows['purchase_order'])->toBe('ok')
        ->and($rows['noa_signed'])->toBe('ok')
        ->and(Activity::query()->where('event', 'po_checklist_saved')->count())->toBe(1);

    // A second click finds nothing more to mark.
    bundle_found($user, $po)->assertSessionHasNoErrors();

    expect(Activity::query()->where('event', 'po_checklist_saved')->count())->toBe(1);
});

it('writes the Reviewer\'s side when the Reviewer marks the found papers', function () {
    $po = bundle_po('uploaded');
    $doc = bundle_doc($po, 12);
    $reviewer = bundle_reviewer();
    bundle_old_marks($doc, ['purchase_order' => 1]);

    bundle_found($reviewer, $po)->assertSessionHasNoErrors();

    $row = PoChecklistItem::query()->where('purchase_order_id', $po->id)->where('item_key', 'purchase_order')->first();

    expect($row->review_state)->toBe('ok')->and($row->state)->toBeNull();
});

it('asks for a reason after Verified, for page marks and for the found-papers button', function () {
    $po = bundle_po('verified');
    $doc = bundle_doc($po, 12);
    $reviewer = bundle_reviewer();

    bundle_save($reviewer, $po, $doc, ['purchase_order' => '1-3'])->assertSessionHasErrors('reason');
    expect(PoDocumentSection::query()->count())->toBe(0);

    bundle_save($reviewer, $po, $doc, ['purchase_order' => '1-3'], 'Marked for the DV check')->assertSessionHasNoErrors();
    expect(PoDocumentSection::query()->count())->toBe(1);

    // A paper with old page marks and no mark yet still needs the reason for the button.
    bundle_old_marks($doc, ['noa_signed' => 5]);
    bundle_found($reviewer, $po)->assertSessionHasErrors('reason');
    bundle_found($reviewer, $po, 'Papers found in the bundle')->assertSessionHasNoErrors();

    expect(PoChecklistItem::query()->where('purchase_order_id', $po->id)->where('item_key', 'noa_signed')->value('review_state'))->toBe('ok');
});

it('lets Procurement and the Reviewer mark, and nobody else, and not a closed PO', function () {
    $po = bundle_po('uploaded');
    $doc = bundle_doc($po, 12);

    bundle_save(bundle_reader(), $po, $doc, ['purchase_order' => '1'])->assertForbidden();
    bundle_found(bundle_reader(), $po)->assertForbidden();
    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1'])->assertSessionHasNoErrors();
    bundle_save(bundle_reviewer(), $po, $doc, ['noa_signed' => '2'])->assertSessionHasNoErrors();

    $po->forceFill(['closed_at' => now()])->save();

    bundle_save(bundle_procurement(), $po, $doc, ['noa_signed' => '3'])->assertForbidden();
    expect(bundle_ranges($doc, 'noa_signed'))->toBe('2');
});

it('refuses a one-page file and a file of another PO', function () {
    $po = bundle_po();
    $other = bundle_po();
    $single = bundle_doc($po, 1, 1, 'single.pdf');
    $foreign = bundle_doc($other, 12, 1, 'foreign.pdf');

    bundle_save(bundle_procurement(), $po, $single, ['purchase_order' => '1'])->assertSessionHasErrors('form');
    bundle_save(bundle_procurement(), $po, $foreign, ['purchase_order' => '1'])->assertNotFound();

    expect(PoDocumentSection::query()->count())->toBe(0);
});

it('marks only the active files of the PO itself, not delivery, termination, replacement or void files', function () {
   $file = fn (array $attributes) => (new PoDocument)->forceFill($attributes + ['status' => 'active']);

    expect(PoDocumentSectionService::eligible($file([])))->toBeTrue()
        ->and(PoDocumentSectionService::eligible($file(['status' => 'void'])))->toBeFalse()
        ->and(PoDocumentSectionService::eligible($file(['delivery_id' => 5])))->toBeFalse()
        ->and(PoDocumentSectionService::eligible($file(['termination_request_id' => 5])))->toBeFalse()
        ->and(PoDocumentSectionService::eligible($file(['replacement_request_id' => 5])))->toBeFalse();
});

it('removes the page marks when the file is voided or removed', function () {
    $service = app(PoDocumentService::class);
    $admin = bundle_user('Admin');

    $po = bundle_po('uploaded');
    $keep = bundle_doc($po, 12, 1, 'keep.pdf');
    $void = bundle_doc($po, 12, 2, 'void.pdf');
    bundle_save(bundle_procurement(), $po, $keep, ['purchase_order' => '1-2'])->assertSessionHasNoErrors();
    bundle_save(bundle_procurement(), $po, $void, ['purchase_order' => '1-2'])->assertSessionHasNoErrors();

    $service->void($po, $void, 'Scanned upside down', $admin);

    expect(PoDocumentSection::query()->where('po_document_id', $void->id)->count())->toBe(0)
        ->and(PoDocumentSection::query()->where('po_document_id', $keep->id)->count())->toBe(1);

    $draft = bundle_po('draft');
    $gone = bundle_doc($draft, 12);
    bundle_save(bundle_procurement(), $draft, $gone, ['purchase_order' => '3'])->assertSessionHasNoErrors();

    $service->remove($draft, $gone, $admin);

    expect(PoDocumentSection::query()->where('po_document_id', $gone->id)->count())->toBe(0);
});

it('keeps the page marks of a file when the order of the files changes', function () {
    $po = bundle_po('draft');
    $first = bundle_doc($po, 5, 1, 'first.pdf');
    $second = bundle_doc($po, 12, 2, 'second.pdf');
    bundle_save(bundle_procurement(), $po, $second, ['noa_signed' => '4-5'])->assertSessionHasNoErrors();

    app(PoDocumentService::class)->move($po, $second, 'up', bundle_procurement());

    expect(bundle_ranges($second, 'noa_signed'))->toBe('4-5')
        ->and(PoDocument::query()->whereKey($second->id)->value('sort_order'))->toBe(1);
});

it('shows the paper marks to everyone who can open the PO, read-only for readers', function () {
    $po = bundle_po('uploaded');
    $doc = bundle_doc($po, 12);
    bundle_save(bundle_procurement(), $po, $doc, ['purchase_order' => '1-2'])->assertSessionHasNoErrors();

    $this->actingAs(bundle_reader())->get("/purchase-orders/{$po->id}")->assertInertia(fn (Assert $page) => $page
        ->where('purchaseOrder.documents.sections.can_edit', false)
        ->where('purchaseOrder.documents.sections.files.0.sections.0.paper_key', 'purchase_order')
        ->where('purchaseOrder.documents.sections.would_mark', 0));
});
