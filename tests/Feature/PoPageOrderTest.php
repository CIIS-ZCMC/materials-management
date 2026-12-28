<?php

use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 4.8j part 2: a new "one paper per file" upload goes right after the last file that holds the same paper.
| Helper names start with "order_" ("grp_" is taken by PoLatePapersTest). qpdf is faked: these tests check the order
| of the files (sort_order), which is the order the combined PDF is built in.
*/

beforeEach(function () {
    Storage::fake('local');
    Process::fake(['*' => Process::result(output: '1', exitCode: 0)]);
    config(['mms.pdf.qpdf_path' => 'qpdf-for-tests']);
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function order_user(string $role = 'Procurement'): User
{
    return User::factory()->create()->assignRole($role);
}

function order_po(string $status = 'draft'): PurchaseOrder
{
    return PurchaseOrder::factory()->create([
        'mode_of_procurement' => 'Nego. Proc. - Emergency Cases',
        'po_date' => '2026-10-08',
        'status' => $status,
    ]);
}

/**
 * @param  list<array{0: string, 1: list<string>}>  $rows  [paper key or "bundle", file names]
 */
function order_upload(PurchaseOrder $po, array $rows, array $extra = [], ?User $user = null)
{
    $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%%EOF\n");
    $groups = array_map(fn (array $row) => ($row[0] === 'bundle'
        ? ['type' => 'po_bundle']
        : ['type' => 'single_paper', 'paper' => $row[0]]) + ['files' => array_map($pdf, $row[1])], $rows);

    return test()->actingAs($user ?? order_user())->post("/purchase-orders/{$po->id}/documents", ['groups' => $groups] + $extra);
}

/** @return list<string> the file names of this PO in page order */
function order_names(PurchaseOrder $po): array
{
    return PoDocument::query()->where('purchase_order_id', $po->id)->orderBy('sort_order')->pluck('original_name')->all();
}

it('places a new paper after the file that already holds it, and says so', function (string $status) {
    $po = order_po($status);
    order_upload($po, [['purchase_order', ['po-1.pdf']]])->assertSessionHasNoErrors();
    order_upload($po, [['burs_obr', ['burs.pdf']]])->assertSessionHasNoErrors();

    order_upload($po, [['purchase_order', ['po-2.pdf']]])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', fn (string $message) => str_contains($message, '"po-2.pdf" was placed after "po-1.pdf"'));

    expect(order_names($po))->toBe(['po-1.pdf', 'po-2.pdf', 'burs.pdf']);

    $audit = Activity::query()->where('event', 'document_uploaded')->latest('id')->firstOrFail();
    expect(json_encode($audit->toArray()))->toContain('placed_after');
})->with(['draft', 'uploaded', 'escalated']);

it('places a new paper after a marked bundle that holds it, without splitting the bundle', function () {
    $po = order_po();
    order_upload($po, [['bundle', ['bundle.pdf']]]);
    order_upload($po, [['burs_obr', ['burs.pdf']]]);
    $bundle = PoDocument::query()->where('original_name', 'bundle.pdf')->firstOrFail();
    $bundle->forceFill(['page_count' => 5])->save();
    $bundle->sections()->make()->forceFill(['paper_key' => 'purchase_order', 'from_page' => 1, 'to_page' => 3])->save();

    order_upload($po, [['purchase_order', ['po-4.pdf']]])->assertSessionHasNoErrors();

    expect(order_names($po))->toBe(['bundle.pdf', 'po-4.pdf', 'burs.pdf']);
});

it('keeps a new paper at the end when no file holds it', function () {
    $po = order_po();
    order_upload($po, [['bundle', ['bundle.pdf']]]);

    order_upload($po, [['noa_signed', ['noa.pdf']]])
        ->assertSessionHas('success', fn (string $message) => ! str_contains($message, 'placed after'));

    expect(order_names($po))->toBe(['bundle.pdf', 'noa.pdf']);
});

it('keeps papers together when several are uploaded at once', function () {
    $po = order_po();
    order_upload($po, [['burs_obr', ['burs-1.pdf']]]);
    order_upload($po, [['noa_signed', ['noa-1.pdf']]]);

    order_upload($po, [['purchase_order', ['po-1.pdf']], ['burs_obr', ['burs-2.pdf', 'burs-3.pdf']], ['noa_signed', ['noa-2.pdf']]])
        ->assertSessionHasNoErrors();

    expect(order_names($po))->toBe(['burs-1.pdf', 'burs-2.pdf', 'burs-3.pdf', 'noa-1.pdf', 'noa-2.pdf', 'po-1.pdf'])
        ->and(PoDocument::query()->orderBy('sort_order')->pluck('sort_order')->unique())->toHaveCount(6);
});

it('uses the last file that holds the paper', function () {
    $po = order_po();
    order_upload($po, [['purchase_order', ['po-1.pdf']]]);
    order_upload($po, [['burs_obr', ['burs.pdf']]]);
    PoDocument::query()->where('original_name', 'burs.pdf')->firstOrFail()
        ->sections()->make()->forceFill(['paper_key' => 'purchase_order', 'from_page' => 2, 'to_page' => 2])->save();
    order_upload($po, [['noa_signed', ['noa.pdf']]]);

    order_upload($po, [['purchase_order', ['po-2.pdf']]]);

    expect(order_names($po))->toBe(['po-1.pdf', 'burs.pdf', 'po-2.pdf', 'noa.pdf']);
});

it('keeps upload order when the setting is "upload"', function () {
    config(['mms.documents.order' => 'upload']);
    $po = order_po();
    order_upload($po, [['purchase_order', ['po-1.pdf']]]);
    order_upload($po, [['burs_obr', ['burs.pdf']]]);
    order_upload($po, [['purchase_order', ['po-2.pdf']]]);

    expect(order_names($po))->toBe(['po-1.pdf', 'burs.pdf', 'po-2.pdf']);
});

it('keeps a late paper at the end', function () {
    $po = order_po();
    order_upload($po, [['purchase_order', ['po-1.pdf']]]);
    order_upload($po, [['burs_obr', ['burs.pdf']]]);
    $po->forceFill(['status' => 'verified'])->save();

    order_upload($po, [['purchase_order', ['late.pdf']]], ['late_reason' => 'Page arrived late'])->assertSessionHasNoErrors();

    expect(order_names($po))->toBe(['po-1.pdf', 'burs.pdf', 'late.pdf']);
});
