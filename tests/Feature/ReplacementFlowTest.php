<?php

namespace Tests\Feature;

use App\Enums\ReplacementStage;
use App\Enums\ReplacementStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoDocument;
use App\Models\PoItem;
use App\Models\PurchaseOrder;
use App\Models\ReplacementItem;
use App\Models\ReplacementRequest;
use App\Models\User;
use App\Repositories\ReplacementRepository;
use App\Services\PoDocumentService;
use App\Support\DeliveryTotals;
use App\Support\ReplacementRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
| Step 8.2b (Flow B, second half): complete and print the Pull-Out Form, the signed copy, supplier retrieved, replacement received
| (the items become "replaced"), the Replacements list, the dashboard widget, What's new and the sidebar badge.
| R3: delivered totals and payment never change.
| Written without running Laravel: run  php artisan test --filter=ReplacementFlowTest
*/
class ReplacementFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake(PoDocumentService::DISK);
        Cache::flush();

        config(['mms.pdf.qpdf_path' => 'qpdf-for-tests']);
        Process::fake(['*' => fn () => Process::result(output: "2\n", exitCode: 0)]);
    }

    // ---- helpers (prefix rf_) ------------------------------------------------------------

    /** @param  list<string>  $permissions */
    private function rf_user(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('MMS Staff');

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /** Holds the four Flow B permissions. */
    private function rf_all(): User
    {
        return $this->rf_user(['replacement.initiate', 'replacement.notify', 'replacement.pullout-form', 'replacement.receive']);
    }

    private function rf_po(string $status = 'verified'): PurchaseOrder
    {
        return PurchaseOrder::factory()->create([
            'status' => $status,
            'emailed_date' => '2026-11-02',
            'delivery_term_days' => 10,
            'due_date' => '2026-11-12',
            'closed_at' => null,
        ]);
    }

    private function rf_row(PurchaseOrder $po, int $quantity = 5): DeliveryItem
    {
        $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'quantity_ordered' => 10]);
        $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id, 'date_received' => '2026-11-18']);

        return DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => $quantity, 'delivered_on' => '2026-11-18']);
    }

    private function rf_url(PurchaseOrder $po, ?ReplacementRequest $r = null, string $action = ''): string
    {
        return "/purchase-orders/{$po->id}/replacements".($r ? "/{$r->id}/{$action}" : '');
    }

    private function rf_today(): string
    {
        return now('Asia/Manila')->toDateString();
    }

    /** A request that has just been recorded (stage Open). */
    private function rf_request(User $user, PurchaseOrder $po, DeliveryItem $row, string $quantity = '2'): ReplacementRequest
    {
        $this->actingAs($user)->post($this->rf_url($po), [
            'reason' => 'The boxes arrived damaged.',
            'supplier_contacted_on' => $this->rf_today(),
            'lines' => [['delivery_item_id' => $row->id, 'quantity' => $quantity]],
        ])->assertSessionHasNoErrors();

        return ReplacementRequest::query()->where('purchase_order_id', $po->id)->latest('id')->firstOrFail();
    }

    private function rf_notice(User $user, PurchaseOrder $po, ReplacementRequest $r): void
    {
        $this->actingAs($user)->post($this->rf_url($po, $r, 'request-notice'))->assertSessionHasNoErrors();
    }

    private function rf_pull_out(User $user, PurchaseOrder $po, ReplacementRequest $r): void
    {
        $this->actingAs($user)->post($this->rf_url($po, $r, 'pull-out'))->assertSessionHasNoErrors();
    }

    private function rf_pdf(string $name = 'signed.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    // ---- the Pull-Out Form ---------------------------------------------------------------

    public function test_the_pull_out_form_needs_the_notice_and_can_be_completed_once(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_all();
        $request = $this->rf_request($user, $po, $this->rf_row($po));

        $this->actingAs($user)->post($this->rf_url($po, $request, 'pull-out'))->assertSessionHasErrors('form');

        $this->rf_notice($user, $po, $request);
        $this->rf_pull_out($user, $po, $request);

        $request->refresh();
        $this->assertSame(ReplacementStage::PullOut, $request->stage());
        $this->assertSame($user->id, (int) $request->pull_out_completed_by);
        $this->assertDatabaseHas('activity_log', ['event' => 'replacement_pull_out_completed', 'log_name' => 'po']);

        $this->actingAs($user)->post($this->rf_url($po, $request, 'pull-out'))->assertSessionHasErrors('form');
    }

    public function test_the_pull_out_form_needs_its_own_permission(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_all();
        $request = $this->rf_request($user, $po, $this->rf_row($po));
        $this->rf_notice($user, $po, $request);

        $this->actingAs($this->rf_user(['replacement.initiate', 'replacement.notify']))->post($this->rf_url($po, $request, 'pull-out'))->assertForbidden();
        $this->assertNull($request->refresh()->pull_out_completed_at);
    }

    public function test_the_form_prints_as_a_pdf_only_after_it_is_completed_and_for_people_who_may(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_all();
        $request = $this->rf_request($user, $po, $this->rf_row($po));
        $this->rf_notice($user, $po, $request);

        // Not completed yet: refused.
        $this->actingAs($user)->get($this->rf_url($po, $request, 'pull-out-form'))->assertForbidden();

        $this->rf_pull_out($user, $po, $request);

        $response = $this->actingAs($user)->get($this->rf_url($po, $request, 'pull-out-form'));
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
        $this->assertDatabaseHas('activity_log', ['event' => 'replacement_pull_out_printed', 'log_name' => 'po']);

        $this->actingAs($this->rf_user(['replacement.initiate', 'replacement.notify']))->get($this->rf_url($po, $request, 'pull-out-form'))->assertForbidden();
        $this->actingAs($user)->get($this->rf_url($this->rf_po(), $request, 'pull-out-form'))->assertNotFound();
    }

    public function test_the_form_step_can_be_switched_off(): void
    {
        config(['mms.replacement.pull_out_required' => false]);

        $po = $this->rf_po();
        $user = $this->rf_all();
        $request = $this->rf_request($user, $po, $this->rf_row($po));
        $this->rf_notice($user, $po, $request);

        $this->actingAs($user)->post($this->rf_url($po, $request, 'pull-out'))->assertSessionHasErrors('form');
        $this->actingAs($user)->post($this->rf_url($po, $request, 'retrieved'), ['retrieved_on' => $this->rf_today()])->assertSessionHasNoErrors();
        $this->assertSame(ReplacementStage::Retrieved, $request->refresh()->stage());
    }

    public function test_the_signed_copy_needs_the_completed_form_and_its_own_permission(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_all();
        $request = $this->rf_request($user, $po, $this->rf_row($po));
        $this->rf_notice($user, $po, $request);

        $upload = fn (User $who) => $this->actingAs($who)->post($this->rf_url($po, $request, 'documents'), [
            'groups' => [['type' => 'pull_out_form', 'files' => [$this->rf_pdf()]]],
        ]);

        $upload($user)->assertSessionHasErrors('form');

        $this->rf_pull_out($user, $po, $request);

        // The Advance Notice Letter holder alone may not add the signed Pull-Out copy.
        $upload($this->rf_user(['replacement.notify']))->assertSessionHasErrors('groups.0.type');

        $upload($user)->assertSessionHasNoErrors();
        $copy = PoDocument::query()->where('replacement_request_id', $request->id)->firstOrFail();
        $this->assertSame('pull_out_form', $copy->type->value);
        $this->assertNull($copy->delivery_id);

        // One active signed copy at a time.
        $upload($user)->assertSessionHasErrors('form');

        // It stays out of the PO documents.
        $this->assertSame([], app(PoDocumentService::class)->rowsFor($po));
    }

    // ---- retrieved and received ----------------------------------------------------------

    public function test_retrieved_comes_after_the_form_and_the_date_is_checked(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_all();
        $request = $this->rf_request($user, $po, $this->rf_row($po));
        $this->rf_notice($user, $po, $request);

        $retrieved = fn (string $date) => $this->actingAs($user)->post($this->rf_url($po, $request, 'retrieved'), ['retrieved_on' => $date]);

        $retrieved($this->rf_today())->assertSessionHasErrors('form'); // the form is not completed yet

        $this->rf_pull_out($user, $po, $request);

        $retrieved(now('Asia/Manila')->subDay()->toDateString())->assertSessionHasErrors('retrieved_on'); // before the notice
        $retrieved(now('Asia/Manila')->addDay()->toDateString())->assertSessionHasErrors('retrieved_on'); // in the future
        $retrieved($this->rf_today())->assertSessionHasNoErrors();

        $this->assertSame(ReplacementStage::Retrieved, $request->refresh()->stage());
        $retrieved($this->rf_today())->assertSessionHasErrors('form'); // once

        $this->actingAs($this->rf_user(['replacement.initiate']))->post($this->rf_url($po, $request, 'retrieved'), ['retrieved_on' => $this->rf_today()])->assertForbidden();
    }

    public function test_received_makes_the_items_replaced_and_changes_nothing_else(): void
    {
        $po = $this->rf_po();
        $row = $this->rf_row($po, 5);
        $user = $this->rf_all();
        $before = DeliveryTotals::progressFor([$po->id])[$po->id] ?? null;

        $request = $this->rf_request($user, $po, $row, '2');
        $received = fn (array $data) => $this->actingAs($user)->post($this->rf_url($po, $request, 'received'), $data);

        $received(['received_on' => $this->rf_today()])->assertSessionHasErrors('form'); // not retrieved yet

        $this->rf_notice($user, $po, $request);
        $this->rf_pull_out($user, $po, $request);
        $this->actingAs($user)->post($this->rf_url($po, $request, 'retrieved'), ['retrieved_on' => $this->rf_today()])->assertSessionHasNoErrors();

        // The supplier has the item, so the request can no longer be withdrawn.
        $this->actingAs($user)->post($this->rf_url($po, $request, 'withdraw'), ['reason' => 'Changed my mind.'])->assertSessionHasErrors('form');

        $received(['received_on' => now('Asia/Manila')->subDay()->toDateString()])->assertSessionHasErrors('received_on');
        $received(['received_on' => $this->rf_today(), 'remarks' => 'All good.'])->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame(ReplacementStage::Received, $request->stage());
        $this->assertSame('All good.', $request->remarks);

        $item = ReplacementItem::query()->where('replacement_request_id', $request->id)->firstOrFail();
        $this->assertSame(ReplacementStatus::Replaced, $item->status);
        $this->assertSame($this->rf_today(), $item->replaced_on->toDateString());

        // R3: the delivered quantity, the totals and the PO status are untouched.
        $this->assertSame('5.000', (string) $row->fresh()->quantity);
        $this->assertSame($before, DeliveryTotals::progressFor([$po->id])[$po->id] ?? null);
        $this->assertSame('verified', $po->fresh()->status->value);

        // The replaced quantity is free again, and a finished request takes no more actions.
        $this->assertSame(5000, collect(ReplacementRule::rows($po->id))->firstWhere('id', $row->id)['available']);
        $received(['received_on' => $this->rf_today()])->assertSessionHasErrors('form');
        $this->assertDatabaseHas('activity_log', ['event' => 'replacement_received', 'log_name' => 'po']);
    }

    // ---- the page --------------------------------------------------------------------------

    public function test_the_tab_sends_what_each_person_may_press(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_all();
        $request = $this->rf_request($user, $po, $this->rf_row($po));
        $this->rf_notice($user, $po, $request);

        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.replacements.open.0.can_complete_pull_out', true)
                ->where('purchaseOrder.replacements.open.0.can_record_retrieved', false)
                ->where('purchaseOrder.replacements.open.0.print_url', null)
                ->where('purchaseOrder.next_step.key', 'upload_advance_letter'));

        $this->rf_pull_out($user, $po, $request);

        $this->actingAs($user)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.replacements.open.0.can_complete_pull_out', false)
                ->where('purchaseOrder.replacements.open.0.can_record_retrieved', true)
                ->whereNot('purchaseOrder.replacements.open.0.print_url', null)
                ->where('purchaseOrder.replacements.open.0.uploadable_types', fn ($types) => collect($types)->pluck('key')->contains('pull_out_form')));

        // Someone who only holds replacement.receive gets the retrieved step, nothing else.
        $receiver = $this->rf_user(['replacement.receive']);
        $this->actingAs($receiver)->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.replacements.open.0.can_record_retrieved', true)
                ->where('purchaseOrder.replacements.open.0.can_complete_pull_out', false)
                ->where('purchaseOrder.replacements.open.0.print_url', null)
                ->where('purchaseOrder.next_step.key', 'record_retrieved'));
    }

    // ---- the list --------------------------------------------------------------------------

    public function test_the_list_is_for_the_replacements_section_and_filters_by_stage(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_all();
        $one = $this->rf_request($user, $po, $this->rf_row($po));
        $two = $this->rf_request($user, $po, $this->rf_row($po));
        $this->rf_notice($user, $po, $two);

        $this->actingAs($this->rf_user([]))->get('/exceptions/replacements')->assertForbidden();

        $this->actingAs($user)->get('/exceptions/replacements')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('exceptions/replacements/index')
                ->where('counts.all', 2)
                ->where('counts.open', 1)
                ->where('counts.notice_requested', 1)
                ->has('requests.data', 2));

        $this->actingAs($user)->get('/exceptions/replacements?stage=open')
            ->assertInertia(fn (Assert $page) => $page
                ->has('requests.data', 1)
                ->where('requests.data.0.id', $one->id)
                ->where('requests.data.0.stage.value', 'open'));

        $this->actingAs($user)->get('/exceptions/replacements?stage=nonsense')->assertInertia(fn (Assert $page) => $page->has('requests.data', 2));
        $this->actingAs($user)->get('/exceptions/replacements?search='.urlencode($po->po_number))->assertInertia(fn (Assert $page) => $page->has('requests.data', 2));
        $this->actingAs($user)->get('/exceptions/replacements?search=no-such-po')->assertInertia(fn (Assert $page) => $page->has('requests.data', 0));
    }

    public function test_the_stage_tabs_agree_with_the_stage_rule(): void
    {
        $po = $this->rf_po();
        $user = $this->rf_user(['replacement.initiate']);
        $now = now();

        $cases = [
            'open' => [],
            'notice_requested' => ['advance_notice_requested_at' => $now],
            'pull_out' => ['advance_notice_requested_at' => $now, 'pull_out_completed_at' => $now],
            'retrieved' => ['advance_notice_requested_at' => $now, 'pull_out_completed_at' => $now, 'supplier_retrieved_on' => '2026-12-01'],
            'received' => ['advance_notice_requested_at' => $now, 'pull_out_completed_at' => $now, 'supplier_retrieved_on' => '2026-12-01', 'received_on' => '2026-12-02'],
            'withdrawn' => ['withdrawn_at' => $now, 'withdrawn_by' => $user->id, 'withdrawal_reason' => 'Test'],
        ];

        $made = [];

        foreach ($cases as $expected => $dates) {
            $request = new ReplacementRequest;
            $request->forceFill(array_merge([
                'purchase_order_id' => $po->id,
                'reason' => 'Test',
                'supplier_contacted_on' => '2026-11-20',
                'recorded_by' => $user->id,
            ], $dates))->save();
            $made[$expected] = $request;
            $this->assertSame($expected, $request->stage()->value);
        }

        $repository = app(ReplacementRepository::class);

        foreach (ReplacementRepository::STAGES as $stage) {
            $query = ReplacementRequest::query();
            $repository->stageScope($query, $stage);
            $ids = $query->pluck('id')->all();

            foreach ($made as $expected => $request) {
                $inTab = in_array($request->id, $ids, true);
                $shouldBe = $stage === 'active' ? $request->stage()->isOpen() : $expected === $stage;
                $this->assertSame($shouldBe, $inTab, "request at {$expected} in tab {$stage}");
            }
        }
    }

    // ---- dashboard, What's new, badge ------------------------------------------------------

    public function test_the_dashboard_widget_whats_new_and_badge_follow_the_replacements_section(): void
    {
        $po = $this->rf_po();
        $row = $this->rf_row($po);
        $user = $this->rf_all();
        $one = $this->rf_request($user, $po, $row, '1');
        $this->rf_request($user, $po, $row, '1');
        $this->rf_notice($user, $po, $one);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.replacement_queue.total', 2)
                ->where('widgets.replacement_queue.open', 1)
                ->where('widgets.replacement_queue.notice_requested', 1)
                ->has('widgets.replacement_queue.rows', 2)
                ->where('widgets.replacement_queue.can_open', true)
                ->where('widgets.whats_new.counts.replacements', 2)
                ->where('widgets.placeholders', [])
                ->where('nav_badges.replacements', 2));

        $this->actingAs($this->rf_user(['po.view']))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('widgets.replacement_queue', null)
                ->where('widgets.whats_new.counts.replacements', 0));

        // A finished or withdrawn request leaves the widget.
        $this->actingAs($user)->post($this->rf_url($po, $one, 'withdraw'), ['reason' => 'Raised by mistake.'])->assertSessionHasNoErrors();
        Cache::flush();

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.replacement_queue.total', 1));
    }
}
