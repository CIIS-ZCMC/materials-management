<?php

namespace Tests\Feature;

use App\Enums\PurchaseOrderStatus;
use App\Events\TerminationDecided;
use App\Events\TerminationSentForApproval;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Models\User;
use App\Support\DeliveryRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
| Step 8.1a (Flow A): record the end-user's request, verify, send for approval, record the decision, withdraw.
| Written without running Laravel: run  php artisan test --filter=TerminationRequestTest
*/
class TerminationRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // ---- helpers (prefix term_) ----------------------------------------------------------

    /** @param  list<string>  $permissions */
    private function term_staff(array $permissions, string $name = 'Rey Reviewer'): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true]);
        $user->assignRole('MMS Staff');

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /** The PO Reviewer job holds both. */
    private function term_reviewer(): User
    {
        return $this->term_staff(['cancel.initiate', 'cancel.finalize']);
    }

    private function term_role(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** @param  array<string, mixed>  $overrides */
    private function term_po(array $overrides = []): PurchaseOrder
    {
        return PurchaseOrder::factory()->create(array_merge([
            'status' => 'verified',
            'emailed_date' => '2026-11-02',
            'delivery_term_days' => 10,
            'due_date' => '2026-11-12',
            'closed_at' => null,
        ], $overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    private function term_payload(array $overrides = []): array
    {
        return array_merge([
            'requester_name' => 'Dr. Ana Santos',
            'requester_office' => 'Pharmacy',
            'requested_on' => now('Asia/Manila')->toDateString(),
            'reason' => 'Supplier did not deliver after the grace period.',
            'support_note' => 'Monitoring report attached to the memo.',
            'proposed_kind' => 'terminated',
        ], $overrides);
    }

    /** @param  array<string, mixed>  $overrides */
    private function term_decision(array $overrides = []): array
    {
        return array_merge([
            'decision' => 'approved',
            'authority' => 'mcc',
            'decided_on' => now('Asia/Manila')->toDateString(),
            'decision_reference' => 'Memo 2026-123',
            'decision_note' => null,
        ], $overrides);
    }

    private function term_url(PurchaseOrder $po, ?TerminationRequest $r = null, string $action = ''): string
    {
        return "/purchase-orders/{$po->id}/termination".($r ? "/{$r->id}/{$action}" : '');
    }

    /** Raises a request and moves it to the given stage: received, verified or for_approval. */
    private function term_request(PurchaseOrder $po, User $user, string $stage = 'received'): TerminationRequest
    {
        $this->actingAs($user)->post($this->term_url($po), $this->term_payload())->assertSessionHasNoErrors();
        $request = TerminationRequest::query()->where('purchase_order_id', $po->id)->latest('id')->firstOrFail();

        if (in_array($stage, ['verified', 'for_approval'], true)) {
            $this->actingAs($user)->post($this->term_url($po, $request, 'verify'), ['verification_note' => 'Report checked.'])->assertSessionHasNoErrors();
        }

        if ($stage === 'for_approval') {
            $this->actingAs($user)->post($this->term_url($po, $request, 'send-for-approval'))->assertSessionHasNoErrors();
        }

        return $request->refresh();
    }

    private function term_audit(PurchaseOrder $po, string $event): int
    {
        return DB::table('activity_log')->where('log_name', 'po')->where('subject_id', $po->id)->where('event', $event)->count();
    }

    // ---- the path ------------------------------------------------------------------------

    public function test_term_a_request_goes_from_received_to_approved_and_the_po_becomes_for_termination(): void
    {
        Event::fake([TerminationSentForApproval::class, TerminationDecided::class]);
        $user = $this->term_reviewer();
        $po = $this->term_po();

        $this->actingAs($user)->post($this->term_url($po), $this->term_payload())
            ->assertRedirect(route('purchase-orders.show', $po).'?tab=termination')
            ->assertSessionHas('success');

        $request = TerminationRequest::query()->sole();
        $this->assertSame('received', $request->stage()->value);
        $this->assertSame($user->id, $request->recorded_by);
        $this->assertTrue($request->rule_provisional);
        $this->assertSame('verified', $po->refresh()->status->value, 'recording a request does not change the PO');

        $this->actingAs($user)->post($this->term_url($po, $request, 'verify'), ['verification_note' => 'Report checked.'])->assertSessionHasNoErrors();
        $this->assertSame('verified', $request->refresh()->stage()->value);
        $this->assertSame('verified', $po->refresh()->status->value);

        $this->actingAs($user)->post($this->term_url($po, $request, 'send-for-approval'))->assertSessionHasNoErrors();
        $this->assertSame('for_approval', $request->refresh()->stage()->value);
        $this->assertSame(PurchaseOrderStatus::ForTerminationApproval, $po->refresh()->status);

        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision())->assertSessionHasNoErrors();
        $request->refresh();
        $this->assertSame('approved', $request->stage()->value);
        $this->assertSame('mcc', $request->authority);
        $this->assertSame('Memo 2026-123', $request->decision_reference);
        $this->assertSame(PurchaseOrderStatus::ForTermination, $po->refresh()->status);

        $this->assertSame(1, $this->term_audit($po, 'termination_requested'));
        $this->assertSame(1, $this->term_audit($po, 'termination_verified'));
        $this->assertSame(2, $this->term_audit($po, 'status_changed'));
        Event::assertDispatchedTimes(TerminationSentForApproval::class, 1);
        Event::assertDispatchedTimes(TerminationDecided::class, 1);
    }

    public function test_term_disapproval_returns_the_po_to_verified_with_the_reason_and_a_new_request_may_follow(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'for_approval');

        $this->actingAs($user)
            ->post($this->term_url($po, $request, 'decision'), $this->term_decision(['decision' => 'disapproved', 'decision_note' => 'Give the supplier one more week.']))
            ->assertSessionHasNoErrors();

        $this->assertSame('disapproved', $request->refresh()->stage()->value);
        $this->assertSame(PurchaseOrderStatus::Verified, $po->refresh()->status);

        $reason = DB::table('activity_log')->where('subject_id', $po->id)->where('event', 'status_changed')->orderByDesc('id')->value('properties');
        $this->assertStringContainsString('one more week', (string) $reason);

        // The disapproved request is closed, so a new one is allowed.
        $this->actingAs($user)->post($this->term_url($po), $this->term_payload())->assertSessionHasNoErrors();
        $this->assertSame(2, TerminationRequest::query()->count());
    }

    public function test_term_a_disapproval_needs_a_reason(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'for_approval');

        $this->actingAs($user)
            ->post($this->term_url($po, $request, 'decision'), $this->term_decision(['decision' => 'disapproved', 'decision_note' => '']))
            ->assertSessionHasErrors('decision_note');

        $this->assertSame(PurchaseOrderStatus::ForTerminationApproval, $po->refresh()->status);
    }

    public function test_term_withdrawing_before_sending_keeps_the_po_verified(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'verified');

        $this->actingAs($user)->post($this->term_url($po, $request, 'withdraw'), ['reason' => 'End-user withdrew the request.'])->assertSessionHasNoErrors();

        $this->assertSame('withdrawn', $request->refresh()->stage()->value);
        $this->assertSame(PurchaseOrderStatus::Verified, $po->refresh()->status);
        $this->assertSame(1, $this->term_audit($po, 'termination_withdrawn'));
        $this->assertSame(0, $this->term_audit($po, 'status_changed'));
    }

    public function test_term_withdrawing_after_sending_returns_the_po_to_verified(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'for_approval');

        $this->actingAs($user)->post($this->term_url($po, $request, 'withdraw'), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($user)->post($this->term_url($po, $request, 'withdraw'), ['reason' => 'Supplier delivered in the meantime.'])->assertSessionHasNoErrors();

        $this->assertSame('withdrawn', $request->refresh()->stage()->value);
        $this->assertSame(PurchaseOrderStatus::Verified, $po->refresh()->status);
    }

    public function test_term_an_approved_request_can_no_longer_be_withdrawn_or_decided_again(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'for_approval');
        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision());

        $this->actingAs($user)->post($this->term_url($po, $request, 'withdraw'), ['reason' => 'Too late now.'])->assertSessionHasErrors('form');
        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision(['decision' => 'disapproved', 'decision_note' => 'Changed mind.']))->assertSessionHasErrors('form');

        $this->assertSame(PurchaseOrderStatus::ForTermination, $po->refresh()->status);
    }

    // ---- refusals ------------------------------------------------------------------------

    public function test_term_only_one_open_request_per_po(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $this->term_request($po, $user);

        $this->actingAs($user)->post($this->term_url($po), $this->term_payload())->assertSessionHasErrors('form');

        $this->assertSame(1, TerminationRequest::query()->count());
    }

    public function test_term_steps_out_of_order_are_refused(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user);

        $this->actingAs($user)->post($this->term_url($po, $request, 'send-for-approval'))->assertSessionHasErrors('form');
        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision())->assertSessionHasErrors('form');

        $this->actingAs($user)->post($this->term_url($po, $request, 'verify'))->assertSessionHasNoErrors();
        $this->actingAs($user)->post($this->term_url($po, $request, 'verify'))->assertSessionHasErrors('form');

        $this->assertSame(PurchaseOrderStatus::Verified, $po->refresh()->status);
    }

    public function test_term_only_a_verified_open_po_can_get_a_request(): void
    {
        $user = $this->term_reviewer();

        foreach (['draft', 'uploaded', 'escalated', 'for_termination_approval', 'for_termination', 'cancelled', 'terminated'] as $status) {
            $po = $this->term_po(['status' => $status, 'po_number' => 'PO-'.$status]);
            $this->actingAs($user)->post($this->term_url($po), $this->term_payload())->assertSessionHasErrors('form');
        }

        $closed = $this->term_po(['po_number' => 'PO-CLOSED', 'closed_at' => now()]);
        $this->actingAs($user)->post($this->term_url($closed), $this->term_payload())->assertSessionHasErrors('form');

        $this->assertSame(0, TerminationRequest::query()->count());
    }

    public function test_term_people_without_the_permission_get_403(): void
    {
        $po = $this->term_po();

        foreach (['Admin', 'Procurement', 'Finance', 'MMS Head'] as $role) {
            $this->actingAs($this->term_role($role))->post($this->term_url($po), $this->term_payload())->assertForbidden();
        }

        // cancel.finalize alone may not raise, verify, send or withdraw; cancel.initiate alone may not decide.
        $initiator = $this->term_staff(['cancel.initiate'], 'Ina Initiator');
        $decider = $this->term_staff(['cancel.finalize'], 'Dex Decider');

        $this->actingAs($decider)->post($this->term_url($po), $this->term_payload())->assertForbidden();
        $request = $this->term_request($po, $initiator, 'verified');
        $this->actingAs($decider)->post($this->term_url($po, $request, 'send-for-approval'))->assertForbidden();
        $this->actingAs($initiator)->post($this->term_url($po, $request, 'send-for-approval'))->assertSessionHasNoErrors();
        $this->actingAs($initiator)->post($this->term_url($po, $request, 'decision'), $this->term_decision())->assertForbidden();
        $this->actingAs($decider)->post($this->term_url($po, $request, 'withdraw'), ['reason' => 'Not mine to withdraw.'])->assertForbidden();
        $this->actingAs($decider)->post($this->term_url($po, $request, 'decision'), $this->term_decision())->assertSessionHasNoErrors();

        $this->assertSame(PurchaseOrderStatus::ForTermination, $po->refresh()->status);
    }

    public function test_term_a_request_of_another_po_is_not_found(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $other = $this->term_po(['po_number' => 'PO-OTHER']);
        $request = $this->term_request($po, $user);

        $this->actingAs($user)->post($this->term_url($other, $request, 'verify'))->assertNotFound();
        $this->assertSame('received', $request->refresh()->stage()->value);
    }

    public function test_term_dates_are_checked(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $tomorrow = now('Asia/Manila')->addDay()->toDateString();

        $this->actingAs($user)->post($this->term_url($po), $this->term_payload(['requested_on' => $tomorrow]))->assertSessionHasErrors('requested_on');
        $this->actingAs($user)->post($this->term_url($po), $this->term_payload(['requester_name' => '', 'reason' => 'x']))->assertSessionHasErrors(['requester_name', 'reason']);

        $this->actingAs($user)->post($this->term_url($po), $this->term_payload(['requested_on' => now('Asia/Manila')->subDays(3)->toDateString()]));
        $request = TerminationRequest::query()->sole();
        $this->actingAs($user)->post($this->term_url($po, $request, 'verify'));
        $this->actingAs($user)->post($this->term_url($po, $request, 'send-for-approval'));

        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision(['decided_on' => $tomorrow]))->assertSessionHasErrors('decided_on');
        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision(['decided_on' => now('Asia/Manila')->subDays(5)->toDateString()]))->assertSessionHasErrors('decided_on');
        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision(['authority' => 'other', 'authority_other' => '']))->assertSessionHasErrors('authority_other');

        $this->assertSame(PurchaseOrderStatus::ForTerminationApproval, $po->refresh()->status);
    }

    public function test_term_deliveries_are_refused_while_waiting_for_approval_and_resume_after_a_disapproval(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $request = $this->term_request($po, $user, 'for_approval');

        $this->assertNotNull(DeliveryRule::addBlockReason($po->refresh()));

        $this->actingAs($user)->post($this->term_url($po, $request, 'decision'), $this->term_decision(['decision' => 'disapproved', 'decision_note' => 'Not enough grounds.']));

        $this->assertNull(DeliveryRule::addBlockReason($po->refresh()));
    }

    // ---- the PO page ---------------------------------------------------------------------

    public function test_term_the_tab_is_hidden_from_viewers_until_a_request_exists_then_read_only(): void
    {
        $po = $this->term_po();
        $viewer = $this->term_staff([], 'Vic Viewer');

        $this->actingAs($viewer)->get("/purchase-orders/{$po->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.termination', null));

        $this->term_request($po, $this->term_reviewer());

        $this->actingAs($viewer)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.termination.open.stage.value', 'received')
                ->where('purchaseOrder.termination.open.requester_name', 'Dr. Ana Santos')
                ->where('purchaseOrder.termination.open.can_verify', false)
                ->where('purchaseOrder.termination.can_raise', false));
    }

    public function test_term_the_reviewer_gets_the_button_and_the_next_steps(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();

        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.termination.can_raise', true)
                ->where('purchaseOrder.termination.open', null));

        $request = $this->term_request($po, $user);

        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.termination.open.can_verify', true)
                ->where('purchaseOrder.next_step.key', 'verify_termination')
                ->where('purchaseOrder.next_step.tab', 'termination'));

        $this->actingAs($user)->post($this->term_url($po, $request, 'verify'));
        $this->actingAs($user)->post($this->term_url($po, $request, 'send-for-approval'));

        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.status.value', 'for_termination_approval')
                ->where('purchaseOrder.termination.open.can_decide', true)
                ->where('purchaseOrder.termination.open.can_withdraw', true)
                ->where('purchaseOrder.termination.deliveries_paused', true)
                ->where('purchaseOrder.next_step.key', 'record_termination_decision'));

        $initiator = $this->term_staff(['cancel.initiate'], 'Ina Initiator');
        $this->actingAs($initiator)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.next_step.key', 'waiting_authority'));
    }

    public function test_term_the_history_tab_shows_the_steps(): void
    {
        $user = $this->term_reviewer();
        $po = $this->term_po();
        $this->term_request($po, $user, 'for_approval');

        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.history', function ($history) {
                $events = collect($history)->pluck('event');

                return $events->contains('termination_requested')
                    && $events->contains('termination_verified')
                    && $events->contains('status_changed');
            }));
    }
}
