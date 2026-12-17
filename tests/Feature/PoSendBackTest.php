<?php

namespace Tests\Feature;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Audit;
use App\Support\NextStepRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Step 4.8a: "Send back to Procurement" (stored status `escalated`). */
class PoSendBackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function withRole(string $role, array $permissions = []): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    private function reviewer(): User
    {
        return $this->withRole('MMS Staff', ['po.review', 'po.escalate']);
    }

    private function po(string $status = 'uploaded'): PurchaseOrder
    {
        return PurchaseOrder::factory()->create(['status' => $status]);
    }

    private function sendBackToProcurement(User $reviewer, PurchaseOrder $po, string $reason): void
    {
        $this->actingAs($reviewer)->post("/purchase-orders/{$po->id}/escalate", ['reason' => $reason])->assertSessionHasNoErrors();
    }

    public function test_sendback_reason_needs_five_characters(): void
    {
        $po = $this->po();

        $this->actingAs($this->reviewer())
            ->post("/purchase-orders/{$po->id}/escalate", ['reason' => 'bad'])
            ->assertSessionHasErrors('reason');

        $this->assertSame(PurchaseOrderStatus::Uploaded, $po->fresh()->status);
    }

    public function test_sendback_can_repeat_and_the_latest_reason_is_shown(): void
    {
        $reviewer = $this->reviewer();
        $procurement = $this->withRole('Procurement');
        $po = $this->po();

        $this->sendBackToProcurement($reviewer, $po, 'Wrong supplier');
        $this->actingAs($procurement)->post("/purchase-orders/{$po->id}/send-back")->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Uploaded, $po->fresh()->status);

        $this->sendBackToProcurement($reviewer, $po->fresh(), 'Wrong quantity');

        $this->actingAs($procurement)
            ->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.escalation.reason', 'Wrong quantity')
                ->has('purchaseOrder.history', 3)
                ->where('purchaseOrder.history.2.reason', 'Wrong supplier'));
    }

    public function test_sendback_reason_logged_under_the_old_label_is_still_shown(): void
    {
        $po = $this->po('escalated');
        Audit::statusChanged($po, 'Uploaded', PurchaseOrderStatus::OLD_ESCALATED_LABEL, 'Returned before the rename', [], 'po');

        $this->actingAs($this->withRole('Procurement'))
            ->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.escalation.reason', 'Returned before the rename'));
    }

    public function test_sendback_appears_in_whats_new_for_procurement_only(): void
    {
        $reviewer = $this->reviewer();
        $po = $this->po();
        $this->sendBackToProcurement($reviewer, $po, 'Wrong supplier');

        $this->actingAs($this->withRole('Procurement'))
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.whats_new.counts.returned', 1));

        foreach ([$reviewer, $this->withRole('Admin')] as $other) {
            $this->actingAs($other)
                ->get('/dashboard')
                ->assertInertia(fn (Assert $page) => $page->where('widgets.whats_new.counts.returned', 0));
        }
    }

    public function test_sendback_leaves_whats_new_once_submitted_again(): void
    {
        $procurement = $this->withRole('Procurement');
        $po = $this->po();
        $this->sendBackToProcurement($this->reviewer(), $po, 'Wrong supplier');
        $this->actingAs($procurement)->post("/purchase-orders/{$po->id}/send-back")->assertSessionHasNoErrors();

        $this->actingAs($procurement)
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('widgets.whats_new.counts.returned', 0));
    }

    public function test_sendback_for_documents_points_procurement_to_the_documents_tab(): void
    {
        $po = $this->po();
        $this->actingAs($this->reviewer())
            ->post("/purchase-orders/{$po->id}/escalate", ['reason' => 'Wrong file', 'needs' => ['documents']])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->withRole('Procurement'))
            ->get("/purchase-orders/{$po->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.escalation.needs', ['documents'])
                ->where('purchaseOrder.next_step.title', 'Fix the documents')
                ->where('purchaseOrder.next_step.tab', 'documents')
                ->where('purchaseOrder.next_step.href', null));
    }

    public function test_sendback_next_step_follows_what_needs_correcting(): void
    {
        $step = fn (array $needs) => NextStepRule::resolve('escalated', ['can_edit' => true, 'po_id' => 7, 'return_needs' => $needs]);

        $this->assertSame('Correct the returned PO', $step([])['title']);
        $this->assertSame('/purchase-orders/7/edit', $step(['details'])['href']);
        $this->assertNull($step(['details'])['tab']);
        $this->assertSame('documents', $step(['details', 'documents'])['tab']);
        $this->assertSame('/purchase-orders/7/edit', $step(['details', 'documents'])['href']);
    }

    public function test_sendback_refuses_an_unknown_need(): void
    {
        $po = $this->po();

        $this->actingAs($this->reviewer())
            ->post("/purchase-orders/{$po->id}/escalate", ['reason' => 'Wrong file', 'needs' => ['price']])
            ->assertSessionHasErrors('needs.0');

        $this->assertSame(PurchaseOrderStatus::Uploaded, $po->fresh()->status);
    }
}
