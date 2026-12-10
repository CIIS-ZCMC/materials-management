<?php

namespace Tests\Feature;

use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/*
| Step 9.1d: "What's new" card, "+N new" pills and sidebar badges. Helpers start with wn_. Written without PHP in the
| writing session: run  php artisan test --filter=DashboardWhatsNewTest
| "Today" is frozen at 2026-12-01 10:00 (Asia/Manila); the window is 48 hours.
| NOT covered here: the returned-DV entry (needs a DV with a number; the query copies returnedDvs(), see the checks list).
*/
class DashboardWhatsNewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Manila'));
        config(['mms.delivery.grace_period_days' => null, 'dashboard.recent_hours' => 48]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param  list<string>  $permissions */
    private function wn_user(array $permissions = []): User
    {
        $user = User::factory()->create(['is_active' => true]);

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $user->givePermissionTo($permission);
        }

        return $user;
    }

    public function test_a_new_po_shows_with_a_link_and_an_old_one_does_not(): void
    {
        $new = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();
        PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create([
            'created_at' => Carbon::now()->subDays(3),
            'updated_at' => Carbon::now()->subDays(3),
        ]);

        $this->actingAs($this->wn_user(['po.view']))
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.whats_new.hours', 48)
                ->where('widgets.whats_new.counts.pos', 1)
                ->has('widgets.whats_new.items', 1)
                ->where('widgets.whats_new.items.0.kind', 'po_added')
                ->where('widgets.whats_new.items.0.href', '/purchase-orders/'.$new->id));
    }

    public function test_a_new_delivery_counts_but_a_voided_one_does_not(): void
    {
        $po = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Verified)->create([
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id]);
        Delivery::factory()->voided()->create(['purchase_order_id' => $po->id]);

        $this->actingAs($this->wn_user(['po.view']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.whats_new.counts.deliveries', 1)
                ->has('widgets.whats_new.items', 1)
                ->where('widgets.whats_new.items.0.kind', 'delivery_recorded')
                ->where('widgets.whats_new.items.0.href', '/purchase-orders/'.$po->id.'?tab=deliveries'));

        $this->assertNotNull($delivery->id);
    }

    public function test_property_lines_are_for_the_property_section_and_po_data_is_not_read_for_them(): void
    {
        $po = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Verified)->create();
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id]);
        $item = DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 4]);

        $this->actingAs($this->wn_user(['equipment.decide']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.whats_new.counts.property', 1)
                ->where('widgets.whats_new.counts.pos', 0)
                ->has('widgets.whats_new.items', 1)
                ->where('widgets.whats_new.items.0.kind', 'property_line')
                ->where('widgets.whats_new.items.0.href', '/property-documents/items/'.$item->id));
    }

    public function test_a_line_with_an_active_decision_is_not_new_work(): void
    {
        $po = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Verified)->create();
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id]);
        $item = DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 4]);

        DB::table('property_decisions')->insert([
            'delivery_item_id' => $item->id,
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

        $this->actingAs($this->wn_user(['equipment.decide']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.whats_new.counts.property', 0)
                ->has('widgets.whats_new.items', 0));
    }

    public function test_a_person_with_none_of_the_kinds_gets_null(): void
    {
        PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();

        $this->actingAs($this->wn_user([]))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.whats_new', null));

        $this->actingAs($this->wn_user(['suppliers.view']))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.whats_new', null));
    }

    public function test_the_deliveries_pill_links_only_for_people_who_may_open_the_deliveries_page(): void
    {
        $this->actingAs($this->wn_user(['po.view']))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.whats_new.counts.deliveries_can_open', false));

        $this->actingAs($this->wn_user(['po.view', 'delivery.encode']))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.whats_new.counts.deliveries_can_open', true));
    }

    public function test_the_feed_does_not_run_more_queries_for_more_rows(): void
    {
        $user = $this->wn_user(['po.view']);
        $this->actingAs($user)->get('/dashboard')->assertOk(); // warm-up (permission cache)

        PurchaseOrder::factory()->count(3)->withStatus(PurchaseOrderStatus::Draft)->create();
        $few = $this->wn_queryCount();

        PurchaseOrder::factory()->count(12)->withStatus(PurchaseOrderStatus::Draft)->create();
        $many = $this->wn_queryCount();

        $this->assertSame($few, $many, 'The "What\'s new" feed runs extra queries per row (N+1).');
    }

    public function test_the_sidebar_gets_a_badge_only_for_sections_the_person_may_open(): void
    {
        PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();

        $this->actingAs($this->wn_user(['po.view']))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('nav_badges', ['purchase-orders' => 1]));

        Cache::flush();

        $this->actingAs($this->wn_user([]))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('nav_badges', []));
    }

    /**
     * Two new POs, one delivery each, and one delivered line (no decision yet) on the first delivery:
     * 2 POs, 2 deliveries and 1 property line are "new". Used by the two agreement tests below.
     */
    private function wn_seedSomeNewWork(): void
    {
        $first = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Verified)->create();
        $second = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Verified)->create();

        $delivery = Delivery::factory()->create(['purchase_order_id' => $first->id]);
        Delivery::factory()->create(['purchase_order_id' => $second->id]);

        $line = PoItem::factory()->create(['purchase_order_id' => $first->id, 'quantity_ordered' => 10]);
        DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => 4]);
    }

    public function test_the_pills_match_the_entries_in_the_feed(): void
    {
        $this->wn_seedSomeNewWork();

        // The pill number of each stat card (counts.pos / deliveries / property) must equal the entries of that kind in the card.
        $this->actingAs($this->wn_user(['po.view', 'equipment.decide']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.whats_new.counts.pos', 2)
                ->where('widgets.whats_new.counts.deliveries', 2)
                ->where('widgets.whats_new.counts.property', 1)
                ->where('widgets.whats_new', function ($whatsNew) {
                    $kinds = collect($whatsNew['items'])->countBy('kind');

                    return ($kinds['po_added'] ?? 0) === $whatsNew['counts']['pos']
                        && ($kinds['delivery_recorded'] ?? 0) === $whatsNew['counts']['deliveries']
                        && ($kinds['property_line'] ?? 0) === $whatsNew['counts']['property'];
                }));
    }

    public function test_the_sidebar_counts_match_the_dashboard_counts_for_the_same_data(): void
    {
        $this->wn_seedSomeNewWork();

        // One person with the three sections: the sidebar badge and the dashboard pill of a section show the same number.
        $this->actingAs($this->wn_user(['po.view', 'delivery.encode', 'equipment.decide']))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('nav_badges.purchase-orders', 2)
                ->where('widgets.whats_new.counts.pos', 2)
                ->where('nav_badges.deliveries', 2)
                ->where('widgets.whats_new.counts.deliveries', 2)
                ->where('nav_badges.property-documents', 1)
                ->where('widgets.whats_new.counts.property', 1));
    }

    private function wn_queryCount(): int
    {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/dashboard')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}