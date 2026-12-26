<?php

use App\Enums\PoDocumentType;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/*
 * Step 4.8j part 1: papers added after a PO is verified. qpdf is faked, so the combined PDF itself is not built here
 * (the order of its pages is unchanged: a late file simply has the highest sort_order of the PO's own files).
 */

beforeEach(function () {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
    config(['mms.pdf.qpdf_path' => 'qpdf-for-tests']);
    Process::fake(['*' => Process::result(exitCode: 0)]);
});

function grp_user(string $role, array $permissions = []): User
{
    $user = User::factory()->create()->assignRole($role);

    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    return $user;
}

function grp_url(PurchaseOrder $po): string
{
    return "/purchase-orders/{$po->id}/documents";
}

function grp_body(?string $reason = 'Permit arrived after verification'): array
{
    $pdf = UploadedFile::fake()->createWithContent('late.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");

    return ['groups' => [['type' => 'po_bundle', 'files' => [$pdf]]]] + ($reason === null ? [] : ['late_reason' => $reason]);
}

/** A PO in this status that already has one file. */
function grp_po(string $status): PurchaseOrder
{
    $po = PurchaseOrder::factory()->create(['status' => $status]);
    $stored = "po-documents/{$po->id}/".Str::uuid().'.pdf';
    Storage::disk('local')->put($stored, "%PDF-1.4\n%%EOF\n");

    PoDocument::create([
        'purchase_order_id' => $po->id,
        'type' => PoDocumentType::PoBundle,
        'original_name' => 'bundle.pdf',
        'stored_path' => $stored,
        'mime' => 'application/pdf',
        'size_bytes' => 15,
        'uploaded_by' => User::factory()->create()->id,
        'sort_order' => 1,
    ]);

    return $po;
}

it('lets Procurement add a paper with a reason, at the end, and records it', function (string $status) {
    $po = grp_po($status);

    $this->actingAs(grp_user('Procurement'))->post(grp_url($po), grp_body())->assertSessionHasNoErrors()->assertRedirect();

    $late = PoDocument::where('original_name', 'late.pdf')->firstOrFail();

    expect($late->sort_order)->toBe(2)
        ->and($late->late_reason)->toBe('Permit arrived after verification')
        ->and(Activity::where('event', 'late_paper_added')->count())->toBe(1)
        ->and($po->fresh()->status->value)->toBe($status);
})->with(['verified', 'for_termination_approval', 'for_termination']);

it('lets the PO Reviewer add a late paper', function () {
    $po = grp_po('verified');

    $this->actingAs(grp_user('MMS Staff', ['documents.reorder']))->post(grp_url($po), grp_body())->assertSessionHasNoErrors();

    expect(PoDocument::count())->toBe(2);
});

it('refuses a late paper without a good reason', function (?string $reason) {
    $po = grp_po('verified');

    $this->actingAs(grp_user('Procurement'))->post(grp_url($po), grp_body($reason))->assertSessionHasErrors('late_reason');

    expect(PoDocument::count())->toBe(1);
})->with([null, '', 'abc']);

it('refuses people without either permission', function (string $role) {
    $po = grp_po('verified');

    $this->actingAs(grp_user($role))->post(grp_url($po), grp_body())->assertForbidden();

    expect(PoDocument::count())->toBe(1);
})->with(['Admin', 'MMS Staff', 'MMS Head', 'Finance']);

it('does not give the PO Reviewer uploads before verification', function (string $status) {
    $po = grp_po($status);

    $this->actingAs(grp_user('MMS Staff', ['documents.reorder']))->post(grp_url($po), grp_body())->assertForbidden();
})->with(['draft', 'uploaded', 'escalated']);

it('keeps void and replace locked after verification', function () {
    $po = grp_po('verified');
    $user = grp_user('Procurement', ['documents.void']);
    $this->actingAs($user)->post(grp_url($po), grp_body());
    $late = PoDocument::where('original_name', 'late.pdf')->firstOrFail();

    $this->actingAs($user)->post(grp_url($po)."/{$late->id}/void", ['reason' => 'Wrong file uploaded'])->assertForbidden();
    $this->actingAs($user)->delete(grp_url($po)."/{$late->id}")->assertForbidden();
});

it('gives no late reason to a file added before verification', function () {
    $po = grp_po('draft');

    $this->actingAs(grp_user('Procurement'))->post(grp_url($po), grp_body())->assertSessionHasNoErrors();

    expect(PoDocument::where('original_name', 'late.pdf')->value('late_reason'))->toBeNull()
        ->and(Activity::where('event', 'late_paper_added')->count())->toBe(0);
});

it('shows the late paper and the add button on the PO page', function () {
    $po = grp_po('verified');
    $user = grp_user('Procurement');
    $this->actingAs($user)->post(grp_url($po), grp_body());

    $this->actingAs($user)->get(route('purchase-orders.show', $po))->assertInertia(fn ($page) => $page
        ->where('purchaseOrder.documents.can_add_late', true)
        ->where('purchaseOrder.documents.can_upload', false)
        ->where('purchaseOrder.documents.can_void', false)
        ->where('purchaseOrder.documents.rows.1.late_reason', 'Permit arrived after verification'));
});

it('locks documents at verified again when late papers are switched off', function () {
    config(['mms.documents.late_papers.allowed' => false]);
    $po = grp_po('verified');

    $this->actingAs(grp_user('Procurement'))->post(grp_url($po), grp_body())->assertForbidden();
});
