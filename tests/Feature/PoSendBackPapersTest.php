<?php

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\PoChecklistService;
use App\Services\PoHistoryService;
use App\Support\NextStepRule;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;

/* Step 4.8i: "With Comments" and the papers ticked when a PO is sent back. Helper names start with "psbp_". */

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['mms.review.require_papers_to_submit' => false]);
});

function psbp_reviewer(): User
{
    $user = User::factory()->create();
    $user->assignRole('MMS Staff');
    $user->givePermissionTo(config('mms_access.job_presets.po-reviewer.permissions'));

    return $user;
}

function psbp_po(): PurchaseOrder
{
    return PurchaseOrder::factory()->create(['mode_of_procurement' => 'Nego. Proc. - Emergency Cases', 'po_date' => '2026-10-08', 'status' => 'uploaded']);
}

it('shows the stored mark "missing" as With Comments', function () {
    $panel = app(PoChecklistService::class)->panel(psbp_po(), psbp_reviewer());

    expect($panel['labels'])->toBe(['ok' => 'OK', 'missing' => 'With Comments', 'na' => 'N/A']);
});

it('asks for a comment with With Comments', function () {
    $po = psbp_po();
    $user = psbp_reviewer();
    $url = "/purchase-orders/{$po->id}/checklist";

    $this->actingAs($user)->put($url, ['items' => [['key' => 'caf', 'state' => 'missing']]])->assertSessionHasErrors('items.0.note');
    $this->actingAs($user)->put($url, ['items' => [['key' => 'caf', 'state' => 'missing', 'note' => 'Not signed']]])->assertSessionHasNoErrors();
});

it('keeps the ticked papers with the return, using the checklist names', function () {
    $po = psbp_po();

    $this->actingAs(psbp_reviewer())->post("/purchase-orders/{$po->id}/escalate", [
        'reason' => 'Please fix the papers',
        'papers' => [['key' => 'caf', 'note' => 'Not signed'], ['key' => 'purchase_request']],
    ])->assertSessionHasNoErrors();

    $escalation = app(PoHistoryService::class)->latestEscalation($po->fresh());

    expect($escalation['papers'])->toBe(['Certification as to Availability of Funds (CAF): Not signed', 'Purchase Request (PR)'])
        ->and($escalation['needs'])->toBe(['documents']);
});

it('refuses a paper that is not on the checklist', function () {
    $po = psbp_po();

    $this->actingAs(psbp_reviewer())->post("/purchase-orders/{$po->id}/escalate", ['reason' => 'Please fix', 'papers' => [['key' => 'not_a_paper']]])
        ->assertSessionHasErrors('form');

    expect($po->fresh()->status->value)->toBe('uploaded');
});

it('points Procurement to the listed papers in the next step', function () {
    $facts = ['can_send_back' => true, 'return_needs' => ['documents']];

    expect(NextStepRule::resolve('escalated', $facts + ['return_papers' => 2])['message'])->toContain('listed below')
        ->and(NextStepRule::resolve('escalated', $facts)['message'])->not->toContain('listed below');
});
