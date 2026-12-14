<?php

namespace Tests\Feature;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoAccessReopen;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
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
class DelayTerminationTest extends TestCase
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

    private function term_from_delay(PurchaseOrder $po, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->delay_staff('po-reviewer'))
            ->post("/purchase-orders/{$po->id}/termination/from-delay", ['reason' => 'Supplier did not deliver']);
    }

    public function test_delay_request_is_refused_before_grace_ends(): void
    {
        $po = $this->delay_po('G-1', now()->toDateString());

        $this->term_from_delay($po)->assertSessionHasErrors('form');
        $this->assertDatabaseCount('termination_requests', 0);
    }

    public function test_delay_request_needs_the_permission(): void
    {
        $this->term_from_delay($this->delay_po(), $this->delay_staff('encoder'))->assertForbidden();
    }

    public function test_term_delay_request_is_recorded_once_and_listed(): void
    {
        $po = $this->delay_po('G-2', '2026-01-05');
        $user = $this->delay_staff('po-reviewer');

        $this->term_from_delay($po, $user)->assertSessionHasNoErrors();
        $this->term_from_delay($po, $user)->assertSessionHasErrors('form');

        $this->assertDatabaseCount('termination_requests', 1);
        $this->assertDatabaseHas('termination_requests', ['origin' => 'delay', 'proposed_kind' => 'terminated', 'requester_name' => $user->name]);
        $this->actingAs($user)->get('/exceptions/cancellations')->assertOk()->assertSee('G-2');
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('G-2');
    }

    public function test_term_switch_off_skips_the_approval(): void
    {
        config(['mms.termination.delay_needs_approval' => false]);
        $po = $this->delay_po('G-3', '2026-01-05');
        $user = $this->delay_staff('po-reviewer');
        $this->term_from_delay($po, $user);
        $id = TerminationRequest::query()->value('id');

        $this->actingAs($user)->post("/purchase-orders/{$po->id}/termination/{$id}/verify");
        $this->actingAs($user)->post("/purchase-orders/{$po->id}/termination/{$id}/send-for-approval")->assertSessionHasNoErrors();

        $this->assertSame('for_termination', $po->fresh()->status->value);
        $this->assertDatabaseHas('termination_requests', ['id' => $id, 'decision' => 'approved', 'authority' => null]);
    }

    public function test_delay_next_step_offers_the_request(): void
    {
        $step = NextStepRule::resolve('verified', ['access_locked' => true, 'is_reviewer' => true, 'can_request_termination' => true]);

        $this->assertSame('request_termination', $step['key']);
    }
}
