<?php

namespace Tests\Feature;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/*
| "Your next step" on the PO page: the controller hands NextStepRule the right facts for each person.
| Written without running Laravel: run  php artisan test --filter=NextStepTest
*/
class NextStepTest extends TestCase
{
    use RefreshDatabase;

    /** @param  list<string>  $permissions */
    private function ns_user(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $user->givePermissionTo($permission);
        }

        return $user;
    }

    public function test_procurement_sees_upload_the_bundle_on_a_draft_without_documents(): void
    {
        $po = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();

        $this->actingAs($this->ns_user(['po.view', 'po.upload-files']))
            ->get('/purchase-orders/'.$po->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.next_step.key', 'upload_bundle')
                ->where('purchaseOrder.next_step.tab', 'documents')
                ->where('purchaseOrder.next_step.tone', 'action'));
    }

    public function test_the_reviewer_sees_review_on_an_uploaded_po_and_the_uploader_sees_waiting(): void
    {
        $po = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Uploaded)->create();

        $this->actingAs($this->ns_user(['po.view', 'po.review', 'po.escalate']))
            ->get('/purchase-orders/'.$po->id)
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.next_step.key', 'review'));

        $this->actingAs($this->ns_user(['po.view', 'po.upload-files']))
            ->get('/purchase-orders/'.$po->id)
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.next_step.key', 'waiting_reviewer')
                ->where('purchaseOrder.next_step.tone', 'wait'));
    }

    public function test_someone_who_only_views_gets_no_next_step(): void
    {
        $po = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();

        $this->actingAs($this->ns_user(['po.view']))
            ->get('/purchase-orders/'.$po->id)
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.next_step', null));
    }

    public function test_a_closed_po_has_no_next_step(): void
    {
        $po = PurchaseOrder::factory()->closed()->create();

        $this->actingAs($this->ns_user(['po.view', 'po.upload-files', 'po.review']))
            ->get('/purchase-orders/'.$po->id)
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.next_step', null));
    }

    public function test_the_page_opens_normally_with_a_tab_in_the_address(): void
    {
        $po = PurchaseOrder::factory()->withStatus(PurchaseOrderStatus::Draft)->create();

        $this->actingAs($this->ns_user(['po.view', 'po.upload-files']))
            ->get('/purchase-orders/'.$po->id.'?tab=documents')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('purchase-orders/show'));
    }
}
