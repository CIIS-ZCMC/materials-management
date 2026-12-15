<?php

namespace Tests\Feature;

use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/*
| Step 9.1. Helpers start with dash_. Written without PHP in the writing session: run
|   php artisan test --filter=DashboardTest
| The red lines VS Code may show on $this->actingAs / Assert are Intelephense false alarms.
| "Today" is frozen at 2026-12-01 (Asia/Manila) so the day counts are exact.
*/
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Manila'));
        config(['mms.delivery.grace_period_days' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param  list<string>  $permissions */
    private function dash_user(array $permissions = []): User
    {
        $user = User::factory()->create(['is_active' => true]);

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $user->givePermissionTo($permission);
        }

        return $user;
    }

    private function dash_verified(array $attributes = []): PurchaseOrder
    {
        return PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Verified)->create($attributes);
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_a_user_with_no_permissions_opens_it_and_gets_no_widgets(): void
    {
        $this->actingAs($this->dash_user())
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard')
                ->where('widgets.po_status', null)
                ->where('widgets.overdue', null)
                ->where('widgets.transactions', null)
                ->where('widgets.suppliers', null)
                ->where('widgets.property', null)
                ->where('widgets.placeholders', []));
    }

    public function test_po_view_alone_gets_only_the_po_widgets(): void
    {
        $this->actingAs($this->dash_user(['po.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->whereNot('widgets.po_status', null)
                ->whereNot('widgets.transactions', null)
                ->where('widgets.overdue', null)
                ->where('widgets.suppliers', null)
                ->where('widgets.property', null));
    }

    public function test_each_extra_permission_unlocks_only_its_widget(): void
    {
        $this->actingAs($this->dash_user(['delay.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->whereNot('widgets.overdue', null)
                ->where('widgets.po_status', null)
                ->where('widgets.suppliers', null));

        $this->actingAs($this->dash_user(['suppliers.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->whereNot('widgets.suppliers', null)
                ->where('widgets.overdue', null));

        $this->actingAs($this->dash_user(['equipment.decide']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->whereNot('widgets.property', null)
                ->where('widgets.suppliers', null));
    }

    public function test_placeholders_follow_the_menu_sections(): void
    {
        $this->actingAs($this->dash_user(['dv.prepare']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.placeholders', []));

        // Step 8.2b: the replacement widget is real now, so it is no longer a placeholder: the section holder gets the widget,
        // everybody else gets null.
        $this->actingAs($this->dash_user(['replacement.initiate']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.placeholders', [])
                ->whereNot('widgets.replacement_queue', null));

        $this->actingAs($this->dash_user(['dv.prepare']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.replacement_queue', null));
    }

    public function test_the_dv_widgets_are_for_the_dv_finance_section_only(): void
    {
        $this->actingAs($this->dash_user(['dv.prepare']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.dv_status.active_total', 0)
                ->where('widgets.dv_status.can_open', true)
                ->where('widgets.finance_returns', ['total' => 0, 'can_open' => true, 'rows' => []])
                ->where('widgets.payment_pipeline.no_dv.count', 0));

        $this->actingAs($this->dash_user(['po.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.dv_status', null)
                ->where('widgets.finance_returns', null)
                ->where('widgets.payment_pipeline', null));

        $this->actingAs($this->dash_user(['dv.review-checklist']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.dv_status.can_open', false));
    }

    public function test_the_pending_dvs_widget_is_for_the_dv_finance_section_only(): void
    {
        $this->actingAs($this->dash_user(['dv.prepare']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.pending_dvs', ['draft' => 0, 'ready_to_send' => 0, 'for_finance' => 0]));

        $this->actingAs($this->dash_user(['po.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.pending_dvs', null));
    }

    public function test_po_status_counts_open_pos_and_counts_closed_ones_apart(): void
    {
        PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();
        PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();
        $this->dash_verified();
        PurchaseOrder::factory()->closed()->create();

        $this->actingAs($this->dash_user(['po.view']))
            ->get('/dashboard')
            ->assertInertia(function (Assert $page) {
                $page->where('widgets.po_status.open_total', 3)
                    ->where('widgets.po_status.closed_total', 1);

                $statuses = collect($page->toArray()['props']['widgets']['po_status']['statuses'])->pluck('count', 'value');

                $this->assertSame(2, $statuses['draft']);
                $this->assertSame(1, $statuses['verified']);
                $this->assertSame(0, $statuses['cancelled']);
            });
    }

    public function test_overdue_lists_only_verified_open_late_pos_most_late_first(): void
    {
        $this->dash_verified(['po_number' => 'LATE-2', 'due_date' => '2026-11-29']);
        $this->dash_verified(['po_number' => 'LATE-10', 'due_date' => '2026-11-21']);
        $this->dash_verified(['po_number' => 'FUTURE', 'due_date' => '2026-12-05']);
        $this->dash_verified(['po_number' => 'TODAY', 'due_date' => '2026-12-01']);
        $this->dash_verified(['po_number' => 'NO-DATE', 'due_date' => null]);
        PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create(['po_number' => 'DRAFT', 'due_date' => '2026-11-01']);
        PurchaseOrder::factory()->closed()->create(['po_number' => 'CLOSED', 'due_date' => '2026-11-01']);

        $this->actingAs($this->dash_user(['delay.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.overdue.total', 2)
                ->where('widgets.overdue.rows.0.po_number', 'LATE-10')
                ->where('widgets.overdue.rows.0.days_late', 10)
                ->where('widgets.overdue.rows.1.po_number', 'LATE-2')
                ->where('widgets.overdue.rows.1.days_late', 2));
    }

    public function test_past_grace_needs_a_grace_period_to_be_set(): void
    {
        $this->dash_verified(['po_number' => 'A', 'due_date' => '2026-11-26']); // 5 days late
        $this->dash_verified(['po_number' => 'B', 'due_date' => '2026-11-29']); // 2 days late

        $user = $this->dash_user(['delay.view']);

        // Not set: nothing is "past grace".
        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.overdue.past_grace', 0)
                ->where('widgets.overdue.grace_days', null));

        config(['mms.delivery.grace_period_days' => 3]);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.overdue.past_grace', 1)
                ->where('widgets.overdue.rows.0.po_number', 'A')
                ->where('widgets.overdue.rows.0.past_grace', true)
                ->where('widgets.overdue.rows.1.past_grace', false));
    }

    public function test_a_fully_delivered_po_is_not_overdue(): void
    {
        $po = $this->dash_verified(['po_number' => 'DONE', 'due_date' => '2026-11-20']);
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 5]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-11-18']);
        DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 5, 'delivered_on' => '2026-11-18']);

        $this->actingAs($this->dash_user(['delay.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.overdue.total', 0));
    }

    public function test_transactions_count_deliveries_per_day_and_skip_voided_ones(): void
    {
        $po = $this->dash_verified();

        Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-12-01']);
        Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-12-01']);
        Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-11-30']);
        Delivery::factory()->voided()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-12-01']);

        $this->actingAs($this->dash_user(['po.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.transactions.today', 2)
                ->where('widgets.transactions.total', 3)
                ->has('widgets.transactions.days', 14)
                ->where('widgets.transactions.days.13.date', '2026-12-01')
                ->where('widgets.transactions.days.13.count', 2)
                ->where('widgets.transactions.days.12.count', 1));
    }

    public function test_suppliers_are_ranked_by_overdue_pos_and_need_the_minimum_of_verified_pos(): void
    {
        $bad = Supplier::factory()->create(['name' => 'Bad Supplier']);
        $small = Supplier::factory()->create(['name' => 'Tiny Supplier']);

        // Bad Supplier: 3 verified POs, 2 overdue.
        $this->dash_verified(['supplier_id' => $bad->id, 'due_date' => '2026-11-20']);
        $this->dash_verified(['supplier_id' => $bad->id, 'due_date' => '2026-11-25']);
        $this->dash_verified(['supplier_id' => $bad->id, 'due_date' => '2026-12-20']);

        // Tiny Supplier: 1 verified PO, overdue, but under the minimum of 3.
        $this->dash_verified(['supplier_id' => $small->id, 'due_date' => '2026-11-20']);

        $this->actingAs($this->dash_user(['suppliers.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->has('widgets.suppliers.rows', 1)
                ->where('widgets.suppliers.rows.0.name', 'Bad Supplier')
                ->where('widgets.suppliers.rows.0.overdue', 2)
                ->where('widgets.suppliers.rows.0.verified', 3)
                ->where('widgets.suppliers.rows.0.share', 67));
    }

    public function test_property_counts_lines_without_a_decision_and_ignores_voided_ones(): void
    {
        $po = $this->dash_verified();
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id]);
        $voided = Delivery::factory()->voided()->create(['purchase_order_id' => $po->id]);

        DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 4]);
        $decided = DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 2]);
        DeliveryItem::factory()->create(['delivery_id' => $voided->id, 'po_item_id' => $line->id, 'quantity' => 3]);

        // One active decision of the NOT equipment band: nothing left to issue, so it is not pending.
        DB::table('property_decisions')->insert([
            'delivery_item_id' => $decided->id,
            'is_equipment' => false,
            'category_default' => false,
            'unit_price_cents' => 100000,
            'band' => 'not_equipment',
            'par_threshold_cents' => 5000000,
            'ics_min_cents' => 100000,
            'rule_provisional' => true,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // One decision in the PAR band with no document issued yet: waiting for documents.
        $needsPar = DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 1]);
        DB::table('property_decisions')->insert([
            'delivery_item_id' => $needsPar->id,
            'is_equipment' => true,
            'category_default' => true,
            'unit_price_cents' => 9000000,
            'band' => 'par',
            'par_threshold_cents' => 5000000,
            'ics_min_cents' => 100000,
            'rule_provisional' => true,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->dash_user(['equipment.decide']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.property.pending_decision', 1)
                ->where('widgets.property.pending_documents', 1));
    }

    public function test_the_dashboard_does_not_run_more_queries_for_more_pos(): void
    {
        $user = $this->dash_user(['po.view', 'delay.view', 'suppliers.view', 'equipment.decide']);
        $this->actingAs($user)->get('/dashboard')->assertOk(); // warm-up (permission cache)

        PurchaseOrder::factory()->count(3)->withStatus(PurchaseOrderStatus::Verified)->create(['due_date' => '2026-11-20']);
        $few = $this->dash_queryCount();

        PurchaseOrder::factory()->count(10)->withStatus(PurchaseOrderStatus::Verified)->create(['due_date' => '2026-11-20']);
        $many = $this->dash_queryCount();

        $this->assertSame($few, $many, 'The dashboard runs extra queries per PO (N+1).');
    }

    private function dash_queryCount(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/dashboard')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}