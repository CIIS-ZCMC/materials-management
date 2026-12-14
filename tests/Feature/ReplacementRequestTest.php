<?php

namespace Tests\Feature;

use App\Enums\DeliveryStatus;
use App\Enums\PurchaseOrderStatus;
use App\Events\ReplacementNoticeRequested;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoDocument;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\ReplacementItem;
use App\Models\ReplacementRequest;
use App\Models\User;
use App\Services\PoDocumentService;
use App\Support\DeliveryTotals;
use App\Support\PoDocumentChecklist;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
| Step 8.2a (Flow B): record a replacement request, request the advance notice, upload the Advance Notice Letter, withdraw.
| R3: nothing here changes delivered totals, the PO status or payment.
| Written without running Laravel: run  php artisan test --filter=ReplacementRequestTest
*/
class ReplacementRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake(PoDocumentService::DISK);
        Cache::flush();

        // qpdf is faked, like in TerminationLegalTest: "--check" exits 0 and "--show-npages" says 2.
        config(['mms.pdf.qpdf_path' => 'qpdf-for-tests']);
        Process::fake(['*' => fn () => Process::result(output: "2\n", exitCode: 0)]);
    }

    // ---- helpers (prefix repl_) ----------------------------------------------------------

    /** @param  list<string>  $permissions */
    private function repl_staff(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('MMS Staff');

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /** The PO Reviewer job holds both. */
    private function repl_reviewer(): User
    {
        return $this->repl_staff(['replacement.initiate', 'replacement.notify']);
    }

    /** @param  array<string, mixed>  $overrides */
    private function repl_po(array $overrides = []): PurchaseOrder
    {
        return PurchaseOrder::factory()->create(array_merge([
            'status' => 'verified',
            'emailed_date' => '2026-11-02',
            'delivery_term_days' => 10,
            'due_date' => '2026-11-12',
            'closed_at' => null,
        ], $overrides));
    }

    /** One delivered row of the given quantity. */
    private function repl_row(PurchaseOrder $po, int $quantity = 5): DeliveryItem
    {
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-11-18']);

        return DeliveryItem::factory()->create([
            'delivery_id' => $delivery->id,
            'po_item_id' => $line->id,
            'quantity' => $quantity,
            'delivered_on' => '2026-11-18',
        ]);
    }

    private function repl_url(PurchaseOrder $po, ?ReplacementRequest $r = null, string $action = ''): string
    {
        return "/purchase-orders/{$po->id}/replacements".($r ? "/{$r->id}/{$action}" : '');
    }

    /** @return array<string, mixed> */
    private function repl_payload(DeliveryItem $row, string $quantity = '2', array $overrides = []): array
    {
        return array_merge([
            'reason' => 'The boxes arrived damaged.',
            'supplier_contacted_on' => now('Asia/Manila')->toDateString(),
            'supplier_contact_note' => 'Called the sales office.',
            'lines' => [['delivery_item_id' => $row->id, 'quantity' => $quantity, 'remarks' => 'Crushed packaging']],
        ], $overrides);
    }

    private function repl_raise(User $user, PurchaseOrder $po, DeliveryItem $row, string $quantity = '2'): ReplacementRequest
    {
        $this->actingAs($user)->post($this->repl_url($po), $this->repl_payload($row, $quantity))->assertSessionHasNoErrors();

        return ReplacementRequest::query()->where('purchase_order_id', $po->id)->latest('id')->firstOrFail();
    }

    private function repl_pdf(string $name = 'letter.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    private function repl_upload(User $user, PurchaseOrder $po, ReplacementRequest $r)
    {
        return $this->actingAs($user)->post($this->repl_url($po, $r, 'documents'), [
            'groups' => [['type' => 'advance_notice_letter', 'files' => [$this->repl_pdf()]]],
        ]);
    }

    // ---- raising -------------------------------------------------------------------------

    public function test_a_request_marks_the_items_for_replacement_and_changes_nothing_else(): void
    {
        $po = $this->repl_po();
        $row = $this->repl_row($po, 5);
        $before = DeliveryTotals::progressFor([$po->id])[$po->id] ?? null;

        $request = $this->repl_raise($this->repl_reviewer(), $po, $row, '2');

        $item = ReplacementItem::query()->where('replacement_request_id', $request->id)->firstOrFail();
        $this->assertSame('for_replacement', $item->status->value);
        $this->assertSame('2.000', (string) $item->quantity);
        $this->assertSame('open', $request->stage()->value);
        $this->assertSame($before, DeliveryTotals::progressFor([$po->id])[$po->id] ?? null);
        $this->assertSame(PurchaseOrderStatus::Verified, $po->fresh()->status);
        $this->assertSame('5.000', (string) $row->fresh()->quantity);
        $this->assertDatabaseHas('activity_log', ['event' => 'replacement_requested', 'log_name' => 'po']);
    }

    public function test_someone_without_the_permission_gets_403(): void
    {
        $po = $this->repl_po();
        $row = $this->repl_row($po);

        $this->actingAs($this->repl_staff([]))->post($this->repl_url($po), $this->repl_payload($row))->assertForbidden();
        $this->assertSame(0, ReplacementRequest::query()->count());
    }

    public function test_the_quantity_cannot_exceed_what_is_left_on_the_row(): void
    {
        $po = $this->repl_po();
        $row = $this->repl_row($po, 5);
        $user = $this->repl_reviewer();

        $this->actingAs($user)->post($this->repl_url($po), $this->repl_payload($row, '6'))->assertSessionHasErrors(['lines.0.quantity']);

        $first = $this->repl_raise($user, $po, $row, '3');

        // 5 delivered, 3 already for replacement: 3 more is too many, 2 is fine.
        $this->actingAs($user)->post($this->repl_url($po), $this->repl_payload($row, '3'))->assertSessionHasErrors(['lines.0.quantity']);
        $this->actingAs($user)->post($this->repl_url($po), $this->repl_payload($row, '2'))->assertSessionHasNoErrors();
        $this->assertSame(2, ReplacementRequest::query()->count());

        // Withdrawing the first one gives its 3 back.
        $this->actingAs($user)->post($this->repl_url($po, $first, 'withdraw'), ['reason' => 'Raised by mistake.'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post($this->repl_url($po), $this->repl_payload($row, '3'))->assertSessionHasNoErrors();
    }

    public function test_a_voided_delivery_or_row_cannot_be_chosen(): void
    {
        $po = $this->repl_po();
        $row = $this->repl_row($po);
        $voided = $this->repl_row($po);
        $voided->delivery->forceFill(['status' => DeliveryStatus::Voided])->save();

        $this->actingAs($this->repl_reviewer())
            ->post($this->repl_url($po), $this->repl_payload($voided))
            ->assertSessionHasErrors(['lines.0.delivery_item_id']);

        $this->actingAs($this->repl_reviewer())->post($this->repl_url($po), $this->repl_payload($row))->assertSessionHasNoErrors();
    }

    public function test_a_row_of_another_po_is_refused(): void
    {
        $po = $this->repl_po();
        $this->repl_row($po);
        $otherRow = $this->repl_row($this->repl_po());

        $this->actingAs($this->repl_reviewer())
            ->post($this->repl_url($po), $this->repl_payload($otherRow))
            ->assertSessionHasErrors(['lines.0.delivery_item_id']);
    }

    public function test_a_po_that_is_not_verified_or_later_or_is_closed_is_refused(): void
    {
        $user = $this->repl_reviewer();

        $draft = $this->repl_po(['status' => 'draft']);
        $this->actingAs($user)->post($this->repl_url($draft), $this->repl_payload($this->repl_row($draft)))->assertSessionHasErrors('form');

        $closed = $this->repl_po(['closed_at' => now()]);
        $this->actingAs($user)->post($this->repl_url($closed), $this->repl_payload($this->repl_row($closed)))->assertSessionHasErrors('form');

        $terminated = $this->repl_po(['status' => 'terminated']);
        $this->actingAs($user)->post($this->repl_url($terminated), $this->repl_payload($this->repl_row($terminated)))->assertSessionHasNoErrors();
    }

    public function test_a_future_contact_date_and_a_missing_line_are_refused(): void
    {
        $po = $this->repl_po();
        $row = $this->repl_row($po);
        $user = $this->repl_reviewer();

        $this->actingAs($user)->post($this->repl_url($po), $this->repl_payload($row, '1', ['supplier_contacted_on' => now('Asia/Manila')->addDays(3)->toDateString()]))
            ->assertSessionHasErrors('supplier_contacted_on');
        $this->actingAs($user)->post($this->repl_url($po), $this->repl_payload($row, '1', ['lines' => []]))->assertSessionHasErrors('lines');
    }

    // ---- advance notice and letter ---------------------------------------------------------

    public function test_the_advance_notice_is_requested_once_and_fires_the_event(): void
    {
        Event::fake([ReplacementNoticeRequested::class]);

        $po = $this->repl_po();
        $user = $this->repl_reviewer();
        $request = $this->repl_raise($user, $po, $this->repl_row($po));

        $this->actingAs($user)->post($this->repl_url($po, $request, 'request-notice'))->assertSessionHasNoErrors();
        $this->assertSame('notice_requested', $request->refresh()->stage()->value);
        Event::assertDispatchedTimes(ReplacementNoticeRequested::class, 1);

        $this->actingAs($user)->post($this->repl_url($po, $request, 'request-notice'))->assertSessionHasErrors('form');
        Event::assertDispatchedTimes(ReplacementNoticeRequested::class, 1);
    }

    public function test_the_initiator_alone_cannot_request_the_notice(): void
    {
        $po = $this->repl_po();
        $initiator = $this->repl_staff(['replacement.initiate']);
        $request = $this->repl_raise($initiator, $po, $this->repl_row($po));

        $this->actingAs($initiator)->post($this->repl_url($po, $request, 'request-notice'))->assertForbidden();
    }

    public function test_the_letter_needs_the_notice_first_and_only_one_is_active(): void
    {
        $po = $this->repl_po();
        $user = $this->repl_reviewer();
        $request = $this->repl_raise($user, $po, $this->repl_row($po));

        $this->repl_upload($user, $po, $request)->assertSessionHasErrors('form');

        $this->actingAs($user)->post($this->repl_url($po, $request, 'request-notice'))->assertSessionHasNoErrors();
        $this->repl_upload($user, $po, $request)->assertSessionHasNoErrors();

        $letter = PoDocument::query()->where('replacement_request_id', $request->id)->firstOrFail();
        $this->assertSame('advance_notice_letter', $letter->type->value);
        $this->assertNull($letter->delivery_id);
        $this->assertNull($letter->termination_request_id);

        $this->repl_upload($user, $po, $request)->assertSessionHasErrors('form');

        // Void it, then another one can be uploaded.
        $this->actingAs($user)->post($this->repl_url($po, $request, "documents/{$letter->id}/void"), ['reason' => 'Wrong letter attached.'])->assertSessionHasNoErrors();
        $this->repl_upload($user, $po, $request)->assertSessionHasNoErrors();
        $this->assertSame(2, PoDocument::query()->where('replacement_request_id', $request->id)->count());
    }

    public function test_the_letter_never_joins_the_po_documents_or_the_termination_types(): void
    {
        $po = $this->repl_po();
        $user = $this->repl_reviewer();
        $request = $this->repl_raise($user, $po, $this->repl_row($po));
        $this->actingAs($user)->post($this->repl_url($po, $request, 'request-notice'));
        $this->repl_upload($user, $po, $request)->assertSessionHasNoErrors();

        $this->assertSame([], app(PoDocumentService::class)->rowsFor($po));
        $this->assertFalse(PoDocumentChecklist::isTerminationType('advance_notice_letter'));
        $this->assertTrue(PoDocumentChecklist::isReplacementType('advance_notice_letter'));
        $this->assertFalse(PoDocumentChecklist::isReplacementType('delivery_receipt'));
        $this->assertTrue(PoDocumentChecklist::isDeliveryType('advance_notice_letter'));
        $this->assertFalse(app(PoDocumentService::class)->hasActive($po));
    }

    public function test_a_file_is_only_reachable_through_its_own_request(): void
    {
        $po = $this->repl_po();
        $user = $this->repl_reviewer();
        $request = $this->repl_raise($user, $po, $this->repl_row($po));
        $other = $this->repl_raise($user, $po, $this->repl_row($po));
        $this->actingAs($user)->post($this->repl_url($po, $request, 'request-notice'));
        $this->repl_upload($user, $po, $request);
        $letter = PoDocument::query()->where('replacement_request_id', $request->id)->firstOrFail();

        $this->actingAs($user)->get($this->repl_url($po, $request, "documents/{$letter->id}/file"))->assertOk();
        $this->actingAs($user)->get($this->repl_url($po, $other, "documents/{$letter->id}/file"))->assertNotFound();
        $this->actingAs($this->repl_staff([]))->get($this->repl_url($po, $request, "documents/{$letter->id}/file"))->assertForbidden();
        // The PO document routes never reach it.
        $this->actingAs($user)->get("/purchase-orders/{$po->id}/documents/{$letter->id}/file")->assertNotFound();
    }

    // ---- withdraw and the page --------------------------------------------------------------

    public function test_a_withdrawn_request_is_locked(): void
    {
        $po = $this->repl_po();
        $user = $this->repl_reviewer();
        $request = $this->repl_raise($user, $po, $this->repl_row($po));

        $this->actingAs($user)->post($this->repl_url($po, $request, 'withdraw'), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($user)->post($this->repl_url($po, $request, 'withdraw'), ['reason' => 'Supplier fixed it on site.'])->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $request->refresh()->stage()->value);

        $this->actingAs($user)->post($this->repl_url($po, $request, 'request-notice'))->assertSessionHasErrors('form');
        $this->actingAs($user)->post($this->repl_url($po, $request, 'withdraw'), ['reason' => 'Again, for testing.'])->assertSessionHasErrors('form');
    }

    public function test_a_request_of_another_po_is_not_found(): void
    {
        $po = $this->repl_po();
        $user = $this->repl_reviewer();
        $request = $this->repl_raise($user, $po, $this->repl_row($po));
        $otherPo = $this->repl_po();

        $this->actingAs($user)->post($this->repl_url($otherPo, $request, 'request-notice'))->assertNotFound();
    }

    public function test_the_page_sends_the_tab_only_to_people_who_need_it(): void
    {
        $po = $this->repl_po();
        $row = $this->repl_row($po);
        $viewer = $this->repl_staff([]);

        $this->actingAs($viewer)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.replacements', null));

        $user = $this->repl_reviewer();
        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.replacements.can_raise', true)
                ->where('purchaseOrder.replacements.lines.0.id', $row->id)
                ->where('purchaseOrder.replacements.lines.0.available', '5'));

        $this->repl_raise($user, $po, $row, '2');

        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.replacements.open.0.stage.value', 'open')
                ->where('purchaseOrder.replacements.open.0.can_request_notice', true)
                ->where('purchaseOrder.replacements.lines.0.available', '3')
                ->where('purchaseOrder.next_step.key', 'request_advance_notice')
                ->where('purchaseOrder.next_step.tab', 'replacements'));

        // Someone who only reads the PO sees the request but gets no buttons.
        $this->actingAs($viewer)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.replacements.open.0.can_request_notice', false)
                ->where('purchaseOrder.replacements.can_raise', false));
    }
}
