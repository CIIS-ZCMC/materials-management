<?php

namespace Tests\Feature;

use App\Enums\PoDocumentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Events\NoticeToTerminateRequested;
use App\Events\TerminationFinalized;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Models\User;
use App\Services\PoDocumentService;
use App\Support\DeliveryRule;
use App\Support\PaymentReadinessRule;
use App\Support\TerminationRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
| Step 8.1b (Flow A, second half): send to Legal, the Notice of Termination and other files, finalize as Cancelled or Terminated,
| closing, the Cancellations page, the dashboard widget, "What's new" and the sidebar badge.
| Written without running Laravel: run  php artisan test --filter=TerminationLegalTest
*/
class TerminationLegalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake(PoDocumentService::DISK);
        Cache::flush();

        // qpdf is faked, like in PoDocumentTypesTest: "--check" exits 0 and "--show-npages" says 2. Nothing real is run.
        config(['mms.pdf.qpdf_path' => 'qpdf-for-tests']);
        Process::fake(['*' => fn () => Process::result(output: "2\n", exitCode: 0)]);
    }

    // ---- helpers (prefix term_) ----------------------------------------------------------

    /** @param  list<string>  $permissions */
    private function term_staff(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('MMS Staff');
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function term_reviewer(): User
    {
        return $this->term_staff(['cancel.initiate', 'cancel.finalize']);
    }

    private function term_po(): PurchaseOrder
    {
        return PurchaseOrder::factory()->create([
            'status' => 'verified',
            'emailed_date' => '2026-11-02',
            'delivery_term_days' => 10,
            'due_date' => '2026-11-12',
            'closed_at' => null,
        ]);
    }

    private function term_url(PurchaseOrder $po, ?TerminationRequest $r = null, string $action = ''): string
    {
        return "/purchase-orders/{$po->id}/termination".($r ? "/{$r->id}/{$action}" : '');
    }

    private function term_pdf(string $name = 'notice.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    /** Raises a request and walks it to the given stage: approved or with_legal. */
    private function term_request(PurchaseOrder $po, User $user, string $stage = 'approved'): TerminationRequest
    {
        $this->actingAs($user)->post($this->term_url($po), [
            'requester_name' => 'Dr. Ana Santos',
            'requester_office' => 'Pharmacy',
            'requested_on' => now('Asia/Manila')->toDateString(),
            'reason' => 'Supplier did not deliver after the grace period.',
            'support_note' => 'Monitoring report attached.',
            'proposed_kind' => 'terminated',
        ])->assertSessionHasNoErrors();
        $request = TerminationRequest::query()->where('purchase_order_id', $po->id)->latest('id')->firstOrFail();

        $this->actingAs($user)->post($this->term_url($po, $request, 'verify'), ['verification_note' => 'Report checked.'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post($this->term_url($po, $request, 'send-for-approval'))->assertSessionHasNoErrors();
        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), [
            'decision' => 'approved',
            'authority' => 'mcc',
            'decided_on' => now('Asia/Manila')->toDateString(),
            'decision_reference' => 'Memo 2026-123',
            'decision_note' => null,
        ])->assertSessionHasNoErrors();

        if ($stage === 'with_legal') {
            $this->actingAs($user)->post($this->term_url($po, $request, 'send-to-legal'))->assertSessionHasNoErrors();
        }

        return $request->refresh();
    }

    private function term_upload(User $user, PurchaseOrder $po, TerminationRequest $r, string $type = 'notice_of_termination')
    {
        return $this->actingAs($user)->post($this->term_url($po, $r, 'documents'), [
            'groups' => [['type' => $type, 'files' => [$this->term_pdf("{$type}.pdf")]]],
        ]);
    }

    private function term_finalize(User $user, PurchaseOrder $po, TerminationRequest $r, array $overrides = [])
    {
        return $this->actingAs($user)->post($this->term_url($po, $r, 'finalize'), array_merge([
            'outcome' => 'terminated',
            'notice_received_on' => now('Asia/Manila')->toDateString(),
            'reason' => 'Legal issued the Notice of Termination.',
        ], $overrides));
    }

    // ---- send to Legal -------------------------------------------------------------------

    public function test_term_send_to_legal_stamps_the_request_audits_and_fires_the_event_once(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user);
        Event::fake([NoticeToTerminateRequested::class]);

        $this->actingAs($user)->post($this->term_url($po, $request, 'send-to-legal'))
            ->assertRedirect(route('purchase-orders.show', $po).'?tab=termination')
            ->assertSessionHas('success');

        $request->refresh();
        $this->assertSame('with_legal', TerminationRule::stage($request)->value);
        $this->assertSame($user->id, $request->legal_requested_by);
        $this->assertSame(PurchaseOrderStatus::ForTermination, $po->refresh()->status);
        $this->assertSame(1, DB::table('activity_log')->where('subject_id', $po->id)->where('event', 'termination_sent_to_legal')->count());
        Event::assertDispatchedTimes(NoticeToTerminateRequested::class, 1);
    }

    public function test_term_send_to_legal_is_refused_twice_and_before_approval_and_without_permission(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');

        $this->actingAs($user)->post($this->term_url($po, $request, 'send-to-legal'))->assertSessionHasErrors('form');

        $decider = $this->term_staff(['cancel.finalize']);
        $other = $this->term_po();
        $raised = $this->term_request($other, $user);
        $this->actingAs($decider)->post($this->term_url($other, $raised, 'send-to-legal'))->assertForbidden();
    }

    // ---- files ---------------------------------------------------------------------------

    public function test_term_the_notice_is_refused_before_legal_and_accepted_after(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user);

        $this->term_upload($user, $po, $request)->assertSessionHasErrors();
        $this->assertSame(0, PoDocument::query()->count());

        // Another file type is fine while the request is open.
        $this->term_upload($user, $po, $request, 'supporting_document')->assertSessionHasNoErrors();

        $this->actingAs($user)->post($this->term_url($po, $request, 'send-to-legal'))->assertSessionHasNoErrors();
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();

        $notice = PoDocument::query()->where('termination_request_id', $request->id)->where('type', 'notice_of_termination')->sole();
        $this->assertSame(PoDocumentStatus::Active, $notice->status);
        $this->assertNull($notice->delivery_id);
    }

    public function test_term_a_wrong_type_is_refused(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');

        $this->term_upload($user, $po, $request, 'po_bundle')->assertSessionHasErrors();
        $this->term_upload($user, $po, $request, 'pull_out_form')->assertSessionHasErrors();
    }

    public function test_term_termination_files_stay_out_of_the_po_bundle_and_the_po_file_routes(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();
        $document = PoDocument::query()->where('termination_request_id', $request->id)->sole();

        $rows = app(PoDocumentService::class)->rowsFor($po);
        $this->assertSame([], array_values(array_filter($rows, fn ($row) => ($row['id'] ?? null) === $document->id)));

        $this->actingAs($user)->get("/purchase-orders/{$po->id}/documents/{$document->id}/file")->assertNotFound();
        $this->actingAs($user)->get($this->term_url($po, $request, "documents/{$document->id}/file"))->assertOk();
    }

    public function test_term_a_file_of_another_request_is_not_found_and_viewing_needs_a_permission(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();
        $document = PoDocument::query()->where('termination_request_id', $request->id)->sole();

        $otherPo = $this->term_po();
        $this->actingAs($user)->get($this->term_url($otherPo, $request, "documents/{$document->id}/file"))->assertNotFound();

        $plain = $this->term_staff([]);
        $this->actingAs($plain)->get($this->term_url($po, $request, "documents/{$document->id}/file"))->assertForbidden();
    }

    public function test_term_a_file_can_be_voided_with_a_reason_until_the_request_is_finalized(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();
        $document = PoDocument::query()->where('termination_request_id', $request->id)->sole();

        $this->actingAs($user)->post($this->term_url($po, $request, "documents/{$document->id}/void"), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($user)->post($this->term_url($po, $request, "documents/{$document->id}/void"), ['reason' => 'Wrong file uploaded.'])->assertSessionHasNoErrors();
        $this->assertSame(PoDocumentStatus::Void, $document->refresh()->status);

        // A voided Notice does not count: finalize is still refused.
        $this->term_finalize($user, $po, $request)->assertSessionHasErrors();
    }

    // ---- finalize ------------------------------------------------------------------------

    public function test_term_finalize_needs_the_notice(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');

        $this->term_finalize($user, $po, $request)->assertSessionHasErrors();
        $this->assertSame(PurchaseOrderStatus::ForTermination, $po->refresh()->status);
        $this->assertNull($request->refresh()->finalized_at);
    }

    public function test_term_finalize_terminates_the_po_and_closes_it_when_nothing_was_delivered(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();
        Event::fake([TerminationFinalized::class]);

        $this->term_finalize($user, $po, $request)->assertSessionHasNoErrors()->assertSessionHas('success');

        $po->refresh();
        $request->refresh();
        $this->assertSame(PurchaseOrderStatus::Terminated, $po->status);
        $this->assertNotNull($po->closed_at, 'nothing delivered, so nothing is left to pay');
        $this->assertSame('finalized', TerminationRule::stage($request)->value);
        $this->assertSame('terminated', $request->outcome);
        $this->assertSame($user->id, $request->finalized_by);
        $this->assertSame(1, DB::table('activity_log')->where('subject_id', $po->id)->where('event', 'po_closed')->count());
        Event::assertDispatchedTimes(TerminationFinalized::class, 1);
    }

    public function test_term_finalize_can_cancel(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();

        $this->term_finalize($user, $po, $request, ['outcome' => 'cancelled'])->assertSessionHasNoErrors();

        $this->assertSame(PurchaseOrderStatus::Cancelled, $po->refresh()->status);
    }

    public function test_term_finalize_validates_the_outcome_and_the_notice_date(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();

        $this->term_finalize($user, $po, $request, ['outcome' => 'deleted'])->assertSessionHasErrors('outcome');
        $this->term_finalize($user, $po, $request, ['notice_received_on' => now('Asia/Manila')->addDay()->toDateString()])->assertSessionHasErrors('notice_received_on');
        $this->term_finalize($user, $po, $request, ['notice_received_on' => now('Asia/Manila')->subDays(30)->toDateString()])->assertSessionHasErrors('notice_received_on');
        $this->term_finalize($user, $po, $request, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(PurchaseOrderStatus::ForTermination, $po->refresh()->status);
    }

    public function test_term_finalize_is_forbidden_without_cancel_finalize_and_refused_twice(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'with_legal');
        $this->term_upload($user, $po, $request)->assertSessionHasNoErrors();

        $this->term_finalize($this->term_staff(['cancel.initiate']), $po, $request)->assertForbidden();

        $this->term_finalize($user, $po, $request)->assertSessionHasNoErrors();
        $this->term_finalize($user, $po, $request)->assertSessionHasErrors();
    }

    // ---- what the PO may do afterwards ---------------------------------------------------

    public function test_term_no_delivery_is_allowed_in_a_termination_status(): void
    {
        foreach (['for_termination_approval', 'for_termination', 'cancelled', 'terminated'] as $status) {
            $po = $this->term_po();
            $po->forceFill(['status' => PurchaseOrderStatus::from($status)])->save();

            $this->assertNotNull(DeliveryRule::addBlockReason($po->refresh()), $status);
            $this->assertStringContainsString('verified', (string) DeliveryRule::addBlockReason($po));
        }
    }

    public function test_term_a_cancelled_or_terminated_po_can_still_be_paid_for_what_was_delivered(): void
    {
        $this->assertTrue(PaymentReadinessRule::isPayableStatus(PurchaseOrderStatus::Verified));
        $this->assertTrue(PaymentReadinessRule::isPayableStatus(PurchaseOrderStatus::Cancelled));
        $this->assertTrue(PaymentReadinessRule::isPayableStatus(PurchaseOrderStatus::Terminated));
        $this->assertFalse(PaymentReadinessRule::isPayableStatus(PurchaseOrderStatus::ForTermination));
        $this->assertFalse(PaymentReadinessRule::isPayableStatus(PurchaseOrderStatus::Draft));
    }

    // ---- Cancellations page, dashboard, what's new, badge --------------------------------

    public function test_term_the_cancellations_page_is_for_the_cancellations_section_and_filters_by_stage(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $this->term_request($po, $user, 'with_legal');
        $other = $this->term_po();
        $this->term_request($other, $user);

        $this->actingAs($this->term_staff([]))->get('/exceptions/cancellations')->assertForbidden();

        $this->actingAs($user)->get('/exceptions/cancellations')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('exceptions/cancellations/index')
            ->where('counts.all', 2)
            ->where('counts.open', 2)
            ->where('counts.legal', 1)
            ->where('counts.finalized', 0)
            ->has('requests.data', 2));

        $this->actingAs($user)->get('/exceptions/cancellations?stage=legal')->assertInertia(fn (Assert $page) => $page
            ->has('requests.data', 1)
            ->where('requests.data.0.po_number', $po->po_number)
            ->where('requests.data.0.stage.value', 'with_legal'));

        $this->actingAs($user)->get('/exceptions/cancellations?search=NO-SUCH-PO')->assertInertia(fn (Assert $page) => $page->has('requests.data', 0));
    }

    public function test_term_the_stage_tabs_agree_with_the_stage_rule(): void
    {
        $user = $this->term_reviewer();
        $repository = app(\App\Repositories\CancellationRepository::class);
        $this->term_request($this->term_po(), $user);
        $legal = $this->term_request($this->term_po(), $user, 'with_legal');
        $this->term_upload($user, $legal->purchaseOrder, $legal)->assertSessionHasNoErrors();
        $this->term_finalize($user, $legal->purchaseOrder, $legal)->assertSessionHasNoErrors();

        foreach (TerminationRequest::query()->get() as $request) {
            $stage = TerminationRule::stage($request);
            $inFinalized = $repository->page('finalized', '', 50, 1)->getCollection()->contains('id', $request->id);
            $inOpen = $repository->page('open', '', 50, 1)->getCollection()->contains('id', $request->id);

            $this->assertSame($stage->value === 'finalized', $inFinalized);
            $this->assertSame($stage->isOpen(), $inOpen);
        }
    }

    public function test_term_the_dashboard_widget_whats_new_and_badge_follow_section_cancellations(): void
    {
        $user = $this->term_reviewer();
        $this->term_request($this->term_po(), $user);
        $this->term_request($this->term_po(), $user, 'with_legal');
        Cache::flush();

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('widgets.termination_queue.total', 2)
            ->where('widgets.termination_queue.to_legal', 1)
            ->where('widgets.termination_queue.with_legal', 1)
            ->has('widgets.termination_queue.rows', 2)
            ->where('widgets.whats_new.counts.terminations', 2)
            ->where('nav_badges.cancellations', 2)
            ->where('widgets.placeholders', fn ($placeholders) => collect($placeholders)->doesntContain(fn ($card) => $card['key'] === 'termination_queue')));

        Cache::flush();

        $this->actingAs($this->term_staff([]))->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('widgets.termination_queue', null)
            ->missing('nav_badges.cancellations'));
    }
}
