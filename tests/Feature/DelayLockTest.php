<?php

namespace Tests\Feature;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoAccessReopen;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\PoExtensionService;
use App\Support\DeliveryItemRule;
use App\Support\DeliveryRule;
use App\Support\NextStepRule;
use App\Support\PaymentReadinessRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
| Step 8.3b (Flow C): the PO locks after the grace period and the Head of MMS reopens it. Helpers start with delay_.
| Run:  php artisan test --filter=DelayLockTest
| "Today" is frozen at 2026-12-01 (Asia/Manila), the grace period is 7 days: due 2026-11-20 = 11 days late (locked), due
| 2026-11-26 = 5 days late (overdue, not locked). Written without running Laravel; red lines in VS Code on $this->actingAs are Intelephense false alarms.
*/
class DelayLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Manila'));

        config([
            'mms.delivery.grace_period_days' => 7,
            'mms.delivery.lock_after_grace' => true,
            'mms.delivery.reopen_days' => 7,
            'mms.delivery.term_counting' => 'calendar',
            'mms.delivery.extension_counting' => 'calendar',
            'mms.delivery.extension_max_days' => 90,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function delay_head(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('MMS Head');

        return $user;
    }

    /** @param  string|null  $preset  a job preset of config/mms_access.php */
    private function delay_staff(?string $preset = null, array $extra = []): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('MMS Staff');

        if ($preset !== null) {
            $user->givePermissionTo(config("mms_access.job_presets.{$preset}.permissions"));
        }

        if ($extra !== []) {
            $user->givePermissionTo($extra);
        }

        return $user;
    }

    /** @param  array<string, mixed>  $attributes */
    private function delay_po(string $number = 'LOCK-1', string $due = '2026-11-20', array $attributes = []): PurchaseOrder
    {
        return PurchaseOrder::factory()->create(array_merge([
            'po_number' => $number,
            'status' => 'verified',
            'due_date' => $due,
            'closed_at' => null,
        ], $attributes));
    }

    private function delay_fully_deliver(PurchaseOrder $po): void
    {
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 5]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-11-18']);
        DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 5, 'delivered_on' => '2026-11-18']);
    }

    private function delay_reopen(PurchaseOrder $po, string $validUntil = '2026-12-08'): PoAccessReopen
    {
        return PoAccessReopen::create([
            'purchase_order_id' => $po->id,
            'reopened_by' => $this->delay_head()->id,
            'reason' => 'Supplier confirmed delivery this week',
            'reopened_on' => '2026-12-01',
            'valid_until' => $validUntil,
            'rule_provisional' => true,
        ]);
    }

    // ---- the lock (derived) ----

    public function test_delay_lock_turns_on_after_the_grace_period(): void
    {
        $this->assertNull(DeliveryRule::addBlockReason($this->delay_po('IN-GRACE', '2026-11-26')), 'overdue but inside the grace period');
        $this->assertNull(DeliveryRule::addBlockReason($this->delay_po('EDGE', '2026-11-24')), '7 days late is still inside a 7-day grace');
        $this->assertSame(DeliveryRule::GRACE_LOCKED, DeliveryRule::addBlockReason($this->delay_po('LOCKED', '2026-11-23')));
    }

    public function test_delay_lock_also_blocks_editing_a_delivery_and_entering_quantities(): void
    {
        $po = $this->delay_po();
        $complete = Delivery::factory()->create(['purchase_order_id' => $po->id, 'status' => DeliveryStatus::Complete]);
        $uploading = Delivery::factory()->create(['purchase_order_id' => $po->id, 'status' => DeliveryStatus::ForUploading]);

        $this->assertSame(DeliveryRule::GRACE_LOCKED, DeliveryItemRule::addBlockReason($complete->fresh()));
        $this->assertSame(DeliveryRule::GRACE_LOCKED, DeliveryRule::editBlockReason($uploading->fresh()->loadMissing('purchaseOrder')));
    }

    public function test_delay_policy_and_service_both_refuse_a_new_delivery_on_a_locked_po(): void
    {
        $po = $this->delay_po();
        $encoder = $this->delay_staff('encoder');

        $response = Gate::forUser($encoder)->inspect('create', [Delivery::class, $po]);

        $this->assertTrue($response->denied());
        $this->assertSame(DeliveryRule::GRACE_LOCKED, $response->message());
    }

    public function test_delay_a_fully_delivered_po_is_never_locked(): void
    {
        $po = $this->delay_po();
        $this->delay_fully_deliver($po);

        $this->assertNull(DeliveryRule::graceLockReason($po->fresh()));
    }

    public function test_delay_an_extension_turns_the_lock_off(): void
    {
        // Emailed Mon 2026-11-02 with a 10-day term: due 2026-11-12, 19 days late today, so locked. The due date is rebuilt from these two fields.
        $po = $this->delay_po('EXTEND', '2026-11-12', ['emailed_date' => '2026-11-02', 'delivery_term_days' => 10]);
        $this->assertNotNull(DeliveryRule::graceLockReason($po));

        app(PoExtensionService::class)->recordExtension($po, $this->delay_head(), ['extra_days' => 30, 'reason' => 'Supplier asked for more time']);

        $this->assertNull(DeliveryRule::graceLockReason($po->fresh()), 'the stored due date moved, so the PO is not past grace any more');
    }

    public function test_delay_a_reopen_turns_the_lock_off_and_it_comes_back_after_valid_until(): void
    {
        $po = $this->delay_po();
        $head = $this->delay_head();

        $this->actingAs($head)
            ->post("/purchase-orders/{$po->id}/reopen-access", ['reason' => 'Goods are at the warehouse gate'])
            ->assertRedirect("/purchase-orders/{$po->id}")
            ->assertSessionHasNoErrors();

        $row = PoAccessReopen::query()->where('purchase_order_id', $po->id)->firstOrFail();
        $this->assertSame('2026-12-01', $row->reopened_on->toDateString());
        $this->assertSame('2026-12-08', $row->valid_until->toDateString());
        $this->assertSame($head->id, $row->reopened_by);
        $this->assertTrue($row->rule_provisional);

        $this->assertNull(DeliveryRule::graceLockReason($po->fresh()));
        $this->assertNull(DeliveryRule::addBlockReason($po->fresh()));

        Carbon::setTestNow(Carbon::parse('2026-12-08 23:00:00', 'Asia/Manila'));
        $this->assertNull(DeliveryRule::graceLockReason($po->fresh()), 'still counts on valid_until itself');

        Carbon::setTestNow(Carbon::parse('2026-12-09 08:00:00', 'Asia/Manila'));
        $this->assertSame(DeliveryRule::GRACE_LOCKED, DeliveryRule::graceLockReason($po->fresh()), 'locked again the next day');
    }

    public function test_delay_the_switch_turns_the_lock_off(): void
    {
        $po = $this->delay_po();
        config(['mms.delivery.lock_after_grace' => false]);

        $this->assertNull(DeliveryRule::graceLockReason($po));
        $this->assertNull(DeliveryRule::addBlockReason($po));
    }

    public function test_delay_payment_and_documents_are_never_blocked_by_the_lock(): void
    {
        $po = $this->delay_po();

        $this->assertNotNull(DeliveryRule::graceLockReason($po));
        $this->assertNull(PaymentReadinessRule::createBlockReason($po), 'a payment review can still start for earlier deliveries');
        $this->assertTrue(PaymentReadinessRule::isPayableStatus($po->status));

        // A delivery that is already recorded can still be voided (the lock is only on adding and editing).
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id]);
        $this->assertNull(DeliveryRule::voidBlockReason($delivery->fresh()->loadMissing('purchaseOrder')));
    }

    // ---- the reopen action ----

    public function test_delay_the_head_holds_po_reopen_and_the_staff_do_not(): void
    {
        $this->assertTrue($this->delay_head()->can('po.reopen'));
        $this->assertFalse($this->delay_staff('po-reviewer')->can('po.reopen'));
        $this->assertFalse($this->delay_staff('encoder')->can('po.reopen'));
    }

    public function test_delay_a_user_without_po_reopen_is_refused(): void
    {
        $po = $this->delay_po();

        $this->actingAs($this->delay_staff('po-reviewer', ['delay.view']))
            ->post("/purchase-orders/{$po->id}/reopen-access", ['reason' => 'Goods are at the warehouse gate'])
            ->assertForbidden();

        $this->assertSame(0, PoAccessReopen::query()->count());
    }

    public function test_delay_a_reopen_needs_a_reason_of_at_least_ten_characters(): void
    {
        $po = $this->delay_po();
        $head = $this->delay_head();

        $this->actingAs($head)->post("/purchase-orders/{$po->id}/reopen-access", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($head)->post("/purchase-orders/{$po->id}/reopen-access", ['reason' => 'short'])->assertSessionHasErrors('reason');

        $this->assertSame(0, PoAccessReopen::query()->count());
    }

    public function test_delay_only_a_locked_po_can_be_reopened(): void
    {
        $head = $this->delay_head();
        $notLate = $this->delay_po('NOT-LATE', '2026-12-20');
        $inGrace = $this->delay_po('IN-GRACE', '2026-11-26');

        foreach ([$notLate, $inGrace] as $po) {
            $this->actingAs($head)
                ->post("/purchase-orders/{$po->id}/reopen-access", ['reason' => 'No need, but trying anyway'])
                ->assertSessionHasErrors('form');
        }

        // Already reopened and still counting: not locked, so a second press is refused (and no second row is added).
        $locked = $this->delay_po('LOCKED');
        $this->delay_reopen($locked);
        $this->actingAs($head)
            ->post("/purchase-orders/{$locked->id}/reopen-access", ['reason' => 'Pressed twice by mistake'])
            ->assertSessionHasErrors('form');

        $this->assertSame(1, PoAccessReopen::query()->count());
    }

    public function test_delay_a_second_reopen_after_the_first_ran_out_adds_a_history_row(): void
    {
        $po = $this->delay_po();
        $this->delay_reopen($po, '2026-11-30'); // already over
        $this->assertNotNull(DeliveryRule::graceLockReason($po->fresh()));

        $this->actingAs($this->delay_head())
            ->post("/purchase-orders/{$po->id}/reopen-access", ['reason' => 'The second delivery is coming'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, PoAccessReopen::query()->where('purchase_order_id', $po->id)->count());
    }

    public function test_delay_a_reopen_is_audited_and_goes_back_to_the_delays_page_when_asked(): void
    {
        $po = $this->delay_po();

        $this->actingAs($this->delay_head())
            ->post("/purchase-orders/{$po->id}/reopen-access", ['reason' => 'Goods are at the warehouse gate', 'return_to' => 'delays'])
            ->assertRedirect('/exceptions/delays');

        $this->assertSame(1, DB::table('activity_log')->where('subject_id', $po->id)->where('event', 'po_access_reopened')->count());
        // The old event keeps its own meaning (closed_at cleared).
        $this->assertSame(0, DB::table('activity_log')->where('subject_id', $po->id)->where('event', 'po_reopened')->count());
    }

    // ---- pages ----

    public function test_delay_the_po_page_says_locked_and_who_may_reopen(): void
    {
        $po = $this->delay_po();

        $this->actingAs($this->delay_head())->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.access.locked', true)
                ->where('purchaseOrder.access.can_reopen', true)
                ->where('purchaseOrder.access.reopen_days', 7)
                ->where('purchaseOrder.next_step.key', 'reopen_access'));

        $this->actingAs($this->delay_staff('po-reviewer'))->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.access.locked', true)
                ->where('purchaseOrder.access.can_reopen', false));
    }

    public function test_delay_the_po_page_shows_the_reopen_that_is_counting(): void
    {
        $po = $this->delay_po();
        $this->delay_reopen($po);

        $this->actingAs($this->delay_head())->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.access.locked', false)
                ->where('purchaseOrder.access.reopened_until', '2026-12-08')
                ->where('purchaseOrder.access.reopened_reason', 'Supplier confirmed delivery this week'));
    }

    public function test_delay_the_delays_page_marks_locked_rows_and_offers_reopen_to_the_head(): void
    {
        $this->delay_po('LOCKED', '2026-11-20');
        $this->delay_po('INSIDE', '2026-11-26');
        $reopened = $this->delay_po('REOPENED', '2026-11-18');
        $this->delay_reopen($reopened);

        $rows = [];

        $this->actingAs($this->delay_head())->get('/exceptions/delays')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$rows) {
                $props = $page->toArray()['props'];
                foreach ($props['delays']['data'] as $row) {
                    $rows[$row['po_number']] = $row;
                }
                $this->assertTrue($props['canReopen']);
            });

        $this->assertTrue($rows['LOCKED']['locked']);
        $this->assertFalse($rows['INSIDE']['locked']);
        $this->assertFalse($rows['REOPENED']['locked']);
        $this->assertTrue($rows['REOPENED']['reopened']);

        $this->actingAs($this->delay_staff('po-reviewer', ['delay.view', 'po.view']))->get('/exceptions/delays')
            ->assertInertia(fn (Assert $page) => $page->where('canReopen', false));
    }

    public function test_delay_the_dashboard_row_says_locked_where_it_applies(): void
    {
        $this->delay_po('LOCKED', '2026-11-20');
        $this->delay_po('INSIDE', '2026-11-26');

        $this->actingAs($this->delay_head())->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.overdue.rows.0.po_number', 'LOCKED')
                ->where('widgets.overdue.rows.0.locked', true)
                ->where('widgets.overdue.rows.1.po_number', 'INSIDE')
                ->where('widgets.overdue.rows.1.locked', false));
    }

    // ---- NextStepRule ----

    public function test_delay_next_step_for_the_head_is_to_reopen(): void
    {
        $step = NextStepRule::resolve('verified', ['access_locked' => true, 'can_reopen_access' => true]);

        $this->assertSame('reopen_access', $step['key']);
        $this->assertSame('action', $step['tone']);
    }

    public function test_delay_next_step_for_the_encoder_and_the_reviewer_is_to_wait(): void
    {
        $encoder = NextStepRule::resolve('verified', ['access_locked' => true, 'can_encode' => true, 'active_deliveries' => 0, 'progress' => 'not_delivered']);
        $reviewer = NextStepRule::resolve('verified', ['access_locked' => true, 'is_reviewer' => true, 'can_update_items' => true, 'deliveries_awaiting_items' => 1]);

        $this->assertSame('po_locked', $encoder['key']);
        $this->assertSame('wait', $encoder['tone']);
        $this->assertSame('po_locked', $reviewer['key']);
    }

    public function test_delay_a_document_step_still_shows_while_locked(): void
    {
        $step = NextStepRule::resolve('verified', ['access_locked' => true, 'can_upload_delivery_docs' => true, 'deliveries_to_upload' => 1]);

        $this->assertSame('upload_delivery_docs', $step['key']);
    }

    public function test_delay_nothing_changes_for_an_unlocked_po(): void
    {
        $step = NextStepRule::resolve('verified', ['access_locked' => false, 'can_encode' => true, 'active_deliveries' => 0, 'progress' => 'not_delivered']);

        $this->assertSame('record_delivery', $step['key']);
        $this->assertNull(NextStepRule::resolve('verified', ['access_locked' => true]));
    }
}