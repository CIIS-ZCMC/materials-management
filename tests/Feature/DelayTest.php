<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/*
| Step 8.3a: the overdue badge on the PO list and the PO page, and the Delays page. Helpers start with delay_. Run:
|   php artisan test --filter=DelayTest
| "Today" is frozen at 2026-12-01 (Asia/Manila). The grace value is set to 7 in setUp (the provisional default) so the
| numbers do not depend on .env. Written without PHP in the writing session; the red lines VS Code may show on
| $this->actingAs / Assert are Intelephense false alarms.
*/
class DelayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Manila'));

        config([
            'mms.delivery.grace_period_days' => 7,
            'mms.delivery.term_counting' => 'calendar',
            'mms.delivery.extension_counting' => 'working',
            'mms.delivery.extension_max_days' => 90,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param  list<string>  $permissions */
    private function delay_user(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** @param  array<string, mixed>  $attributes */
    private function delay_po(string $number, ?string $dueDate, array $attributes = []): PurchaseOrder
    {
        return PurchaseOrder::factory()->create(array_merge([
            'po_number' => $number,
            'status' => 'verified',
            'due_date' => $dueDate,
            'closed_at' => null,
        ], $attributes));
    }

    private function delay_fully_deliver(PurchaseOrder $po): void
    {
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 5]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-11-18']);
        DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 5, 'delivered_on' => '2026-11-18']);
    }

    /**
     * The rows of the PO list keyed by PO number.
     *
     * @return array<string, array<string, mixed>>
     */
    private function delay_list_rows(User $user, string $query = ''): array
    {
        $rows = [];

        $this->actingAs($user)
            ->get('/purchase-orders'.$query)
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$rows) {
                foreach ($page->toArray()['props']['purchaseOrders']['data'] as $row) {
                    $rows[$row['po_number']] = $row;
                }
            });

        return $rows;
    }

    // ---- PO list badge ----

    public function test_the_po_list_shows_overdue_and_past_grace_on_late_verified_pos(): void
    {
        $this->delay_po('LATE-5', '2026-11-26');   // 5 days late, inside the 7-day grace
        $this->delay_po('LATE-10', '2026-11-21');  // 10 days late, past grace

        $rows = $this->delay_list_rows($this->delay_user(['po.view']));

        $this->assertSame(['value' => 'overdue', 'label' => 'Overdue', 'days_late' => 5], $rows['LATE-5']['timing']);
        $this->assertSame(['value' => 'past_grace', 'label' => 'Past grace period', 'days_late' => 10], $rows['LATE-10']['timing']);
    }

    public function test_no_badge_when_on_time_without_a_due_date_not_verified_or_fully_delivered(): void
    {
        $this->delay_po('TODAY', '2026-12-01');
        $this->delay_po('FUTURE', '2026-12-10');
        $this->delay_po('NO-DATE', null);
        $this->delay_po('UPLOADED', '2026-11-01', ['status' => 'uploaded']);
        $this->delay_fully_deliver($this->delay_po('DONE', '2026-11-20'));

        $rows = $this->delay_list_rows($this->delay_user(['po.view']));

        foreach (['TODAY', 'FUTURE', 'NO-DATE', 'UPLOADED', 'DONE'] as $number) {
            $this->assertNull($rows[$number]['timing'], "{$number} should have no badge");
        }
    }

    public function test_the_closed_view_never_shows_a_badge(): void
    {
        PurchaseOrder::factory()->closed()->create(['po_number' => 'CLOSED', 'due_date' => '2026-11-01']);

        $rows = $this->delay_list_rows($this->delay_user(['po.view']), '?view=closed');

        $this->assertNull($rows['CLOSED']['timing']);
    }

    public function test_the_badge_adds_no_query_per_row(): void
    {
        $user = $this->delay_user(['po.view']);
        $this->actingAs($user)->get('/purchase-orders')->assertOk(); // warm-up (permission cache)

        foreach (range(1, 3) as $i) {
            $this->delay_po("FEW-{$i}", '2026-11-20');
        }
        $few = $this->delay_query_count('/purchase-orders');

        foreach (range(1, 10) as $i) {
            $this->delay_po("MANY-{$i}", '2026-11-20');
        }
        $many = $this->delay_query_count('/purchase-orders');

        $this->assertSame($few, $many, 'The PO list runs extra queries per row (N+1).');
    }

    // ---- PO page ----

    public function test_the_po_page_shows_the_same_badge_as_the_list(): void
    {
        $po = $this->delay_po('LATE-10', '2026-11-21');

        $this->actingAs($this->delay_user(['po.view']))
            ->get("/purchase-orders/{$po->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.timing.value', 'past_grace')
                ->where('purchaseOrder.timing.days_late', 10));
    }

    public function test_an_approved_extension_clears_the_badge(): void
    {
        // Emailed Mon 2026-11-02, 10 calendar days: due Thu 2026-11-12, so 19 days late today.
        $po = $this->delay_po('EXTEND', '2026-11-12', ['emailed_date' => '2026-11-02', 'delivery_term_days' => 10]);
        $viewer = $this->delay_user(['po.view']);

        $this->assertSame(19, $this->delay_list_rows($viewer)['EXTEND']['timing']['days_late']);

        $reviewer = User::factory()->create(['is_active' => true]);
        $reviewer->assignRole('MMS Staff');
        $reviewer->givePermissionTo('extension.manage');

        // 20 working days from Thu 12 Nov = Thu 10 Dec.
        $this->actingAs($reviewer)
            ->post("/purchase-orders/{$po->id}/extensions", ['extra_days' => 20, 'reason' => 'Supplier asked for more time'])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-12-10', $po->refresh()->due_date->toDateString());
        $this->assertNull($this->delay_list_rows($viewer)['EXTEND']['timing']);
    }

    // ---- Dashboard (same function) ----

    public function test_the_dashboard_counts_the_same_days_as_the_badge(): void
    {
        $this->delay_po('LATE-10', '2026-11-21');

        $this->actingAs($this->delay_user(['delay.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.overdue.rows.0.days_late', 10)
                ->where('widgets.overdue.rows.0.past_grace', true)
                ->where('widgets.overdue.grace_days', 7)
                ->where('widgets.overdue.grace_provisional', true));
    }

    // ---- Delays page ----

    public function test_the_delays_page_needs_delay_view(): void
    {
        $this->actingAs($this->delay_user(['po.view']))->get('/exceptions/delays')->assertForbidden();

        $this->actingAs($this->delay_user(['delay.view']))
            ->get('/exceptions/delays')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('exceptions/delays/index'));
    }

    public function test_delay_request_termination_alone_opens_the_section_but_not_the_list(): void
    {
        $this->actingAs($this->delay_user(['delay.request-termination']))->get('/exceptions/delays')->assertForbidden();
    }

    public function test_the_delays_page_lists_late_pos_most_late_first_with_counts(): void
    {
        $this->delay_po('LATE-2', '2026-11-29');
        $this->delay_po('LATE-10', '2026-11-21');
        $this->delay_po('LATE-8', '2026-11-23');
        $this->delay_po('FUTURE', '2026-12-05');
        $this->delay_po('UPLOADED', '2026-11-01', ['status' => 'uploaded']);
        PurchaseOrder::factory()->closed()->create(['po_number' => 'CLOSED', 'status' => 'verified', 'due_date' => '2026-11-01']);
        $this->delay_fully_deliver($this->delay_po('DONE', '2026-11-20'));

        $this->actingAs($this->delay_user(['delay.view']))
            ->get('/exceptions/delays')
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts', ['all' => 3, 'overdue' => 1, 'past_grace' => 2])
                ->where('delays.total', 3)
                ->where('delays.data.0.po_number', 'LATE-10')
                ->where('delays.data.0.days_late', 10)
                ->where('delays.data.0.timing', 'past_grace')
                ->where('delays.data.1.po_number', 'LATE-8')
                ->where('delays.data.2.po_number', 'LATE-2')
                ->where('delays.data.2.timing', 'overdue')
                ->where('grace', ['days' => 7, 'provisional' => true])
                ->where('canOpenPo', false));
    }

    public function test_the_filter_keeps_only_overdue_or_past_grace_and_ignores_bad_values(): void
    {
        $this->delay_po('LATE-2', '2026-11-29');
        $this->delay_po('LATE-10', '2026-11-21');
        $user = $this->delay_user(['delay.view', 'po.view']);

        $this->actingAs($user)->get('/exceptions/delays?filter=past_grace')
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.filter', 'past_grace')
                ->where('delays.total', 1)
                ->where('delays.data.0.po_number', 'LATE-10')
                ->where('counts.all', 2)
                ->where('canOpenPo', true));

        $this->actingAs($user)->get('/exceptions/delays?filter=overdue')
            ->assertInertia(fn (Assert $page) => $page
                ->where('delays.total', 1)
                ->where('delays.data.0.po_number', 'LATE-2'));

        $this->actingAs($user)->get('/exceptions/delays?filter=nonsense')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.filter', '')
                ->where('delays.total', 2));
    }

    public function test_search_matches_po_number_and_supplier_name(): void
    {
        $acme = Supplier::factory()->create(['name' => 'Acme Medical Supply']);
        $other = Supplier::factory()->create(['name' => 'Zeta Trading']);
        $this->delay_po('PO-ALPHA', '2026-11-25', ['supplier_id' => $other->id]);
        $this->delay_po('PO-BETA', '2026-11-25', ['supplier_id' => $acme->id]);
        $user = $this->delay_user(['delay.view']);

        $this->actingAs($user)->get('/exceptions/delays?search=alpha')
            ->assertInertia(fn (Assert $page) => $page
                ->where('delays.total', 1)
                ->where('delays.data.0.po_number', 'PO-ALPHA')
                ->where('filters.search', 'alpha'));

        $this->actingAs($user)->get('/exceptions/delays?search=acme')
            ->assertInertia(fn (Assert $page) => $page
                ->where('delays.total', 1)
                ->where('delays.data.0.po_number', 'PO-BETA')
                ->where('delays.data.0.supplier', 'Acme Medical Supply'));
    }

    public function test_with_no_grace_value_nothing_is_past_grace_on_the_delays_page(): void
    {
        config(['mms.delivery.grace_period_days' => null]);
        $this->delay_po('LATE-30', '2026-11-01');

        $this->actingAs($this->delay_user(['delay.view']))
            ->get('/exceptions/delays')
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts', ['all' => 1, 'overdue' => 1, 'past_grace' => 0])
                ->where('grace.days', null));
    }

    public function test_the_delays_page_adds_no_query_per_row(): void
    {
        $user = $this->delay_user(['delay.view']);
        $this->actingAs($user)->get('/exceptions/delays')->assertOk(); // warm-up

        foreach (range(1, 3) as $i) {
            $this->delay_po("FEW-{$i}", '2026-11-20');
        }
        $few = $this->delay_query_count('/exceptions/delays');

        foreach (range(1, 10) as $i) {
            $this->delay_po("MANY-{$i}", '2026-11-20');
        }
        $many = $this->delay_query_count('/exceptions/delays');

        $this->assertSame($few, $many, 'The Delays page runs extra queries per row (N+1).');
    }

    private function delay_query_count(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
