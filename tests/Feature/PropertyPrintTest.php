<?php

use App\Enums\PropertyDocumentStatus;
use App\Enums\PropertyDocumentType;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PoItem;
use App\Models\PropertyDecision;
use App\Models\PropertyDocument;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\PropertyNumberService;
use App\Services\PropertyPrintService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/*
| Step 6.3: printable PAR, Sub-PAR and ICS. Helper names start with "pprint_". The documents are made through the
| real routes of step 6.2. The text of the form is checked in the HTML the service builds (a PDF stream is compressed);
| the PDF itself is checked for its type, its page count and its headers. Not run when written (no Laravel project in
| the writing session): expect small mistakes in the first run.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function pprint_user(array $permissions = ['equipment.decide', 'par.generate', 'ics.generate']): User
{
    $user = User::factory()->create();
    $user->assignRole('MMS Staff');
    $user->givePermissionTo($permissions);

    return $user;
}

function pprint_line(string $price, string $quantity = '5', array $lineExtra = []): DeliveryItem
{
    $po = PurchaseOrder::factory()->create();
    $line = PoItem::factory()->create(['purchase_order_id' => $po->id, 'unit_price' => $price, ...$lineExtra]);
    $line->category->forceFill(['is_equipment' => true])->save();
    $delivery = Delivery::factory()->create(['purchase_order_id' => $po->id]);

    return DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'po_item_id' => $line->id, 'quantity' => $quantity]);
}

function pprint_decision(User $user, DeliveryItem $item): PropertyDecision
{
    test()->actingAs($user)->post("/property-documents/items/{$item->id}/decision", ['is_equipment' => true])->assertSessionHasNoErrors();

    return PropertyDecision::query()->where('delivery_item_id', $item->id)->where('status', 'active')->firstOrFail();
}

/** @return array{par: PropertyDocument, sub_par: PropertyDocument} */
function pprint_par(User $user, PropertyDecision $decision): array
{
    static $n = 0;
    $n++;
    $year = app(PropertyNumberService::class)->currentYear();

    test()->actingAs($user)->post("/property-documents/decisions/{$decision->id}/documents", [
        'type' => 'par',
        'number' => PropertyDocumentType::Par->format($year, $n),
        'sub_par_number' => PropertyDocumentType::SubPar->format($year, $n),
        'user_name' => "Print User {$n}",
        'user_position' => 'Nurse II',
    ])->assertSessionHasNoErrors();

    return [
        'par' => PropertyDocument::query()->where('property_decision_id', $decision->id)->where('type', 'par')->firstOrFail(),
        'sub_par' => PropertyDocument::query()->where('property_decision_id', $decision->id)->where('type', 'sub_par')->firstOrFail(),
    ];
}

function pprint_ics(User $user, PropertyDecision $decision): PropertyDocument
{
    $year = app(PropertyNumberService::class)->currentYear();
    test()->actingAs($user)->post("/property-documents/decisions/{$decision->id}/documents", [
        'type' => 'ics', 'number' => PropertyDocumentType::Ics->format($year, 1),
    ])->assertSessionHasNoErrors();

    return PropertyDocument::query()->where('property_decision_id', $decision->id)->where('type', 'ics')->firstOrFail();
}

it('prints a PAR as a one page A4 PDF and audits it', function () {
    $user = pprint_user();
    $docs = pprint_par($user, pprint_decision($user, pprint_line('60000.00')));

    $response = $this->actingAs($user)->get("/property-documents/documents/{$docs['par']->id}/print");

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(str_starts_with($response->getContent(), '%PDF'))->toBeTrue()
        ->and($response->headers->get('Content-Disposition'))->toContain('inline')->toContain($docs['par']->number.'.pdf');

    $log = Activity::query()->where('log_name', 'property')->where('event', 'property_printed')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->subject_id)->toBe($docs['par']->id)
        ->and($log->properties['pages'])->toBe(1)
        ->and($log->properties['paper'])->toBe('a4')
        ->and($log->properties['total_centavos'])->toBe(30000000)
        ->and($log->properties['download'])->toBeFalse();
});

it('sends the file as a download with ?download=1', function () {
    $user = pprint_user();
    $docs = pprint_par($user, pprint_decision($user, pprint_line('60000.00')));

    $this->actingAs($user)->get("/property-documents/documents/{$docs['par']->id}/print?download=1")
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="'.$docs['par']->number.'.pdf"');
});

it('lays the PAR out with the number, item, total, date and the issuer, and leaves the unknown fields empty', function () {
    $user = pprint_user();
    $item = pprint_line('60000.00', '5');
    $item->poItem->forceFill(['brand' => 'Acer', 'description' => 'Laptop computer 14 inch'])->save();
    $docs = pprint_par($user, pprint_decision($user, $item));

    $built = app(PropertyPrintService::class)->build($docs['par']->fresh());
    $html = $built['html'];

    expect($built['pages'])->toBe(1)
        ->and($built['form'])->toBe('ZCMC-F-MM-01')
        ->and($html)->toContain('PROPERTY ACKNOWLEDGMENT RECEIPT')
        ->and($html)->toContain('PAR No.:')
        ->and($html)->toContain($docs['par']->number)
        ->and($html)->toContain('Laptop computer 14 inch')
        ->and($html)->toContain('Brand: Acer')
        ->and($html)->toContain('300,000.00')
        ->and($html)->toContain($item->delivery->date_received->format('m/d/Y'))
        ->and($html)->toContain('OMIBERTO P. PABLO JR')
        ->and($html)->toContain('Supervising Administrative Officer')
        ->and($html)->toContain('ZAMBOANGA CITY MEDICAL CENTER')
        ->and($html)->not->toContain('Print User'); // the user's name belongs to the Sub-PAR printout only
});

it('prints the Sub-PAR with its own label and the user in the Sub-PAR block', function () {
    $user = pprint_user();
    $docs = pprint_par($user, pprint_decision($user, pprint_line('60000.00')));
    $sub = $docs['sub_par']->fresh();

    $html = app(PropertyPrintService::class)->build($sub)['html'];

    expect($html)->toContain('Sub-PAR No.:')->toContain($sub->number)->toContain((string) $sub->user_name)->toContain('Nurse II');

    $this->actingAs($user)->get("/property-documents/documents/{$sub->id}/print")->assertOk();
});

it('prints the ICS with unit cost, total cost, the Received from block and the end marker', function () {
    $user = pprint_user();
    $item = pprint_line('1500.00', '4');
    $ics = pprint_ics($user, pprint_decision($user, $item));

    $built = app(PropertyPrintService::class)->build($ics->fresh());
    $html = $built['html'];

    expect($built['form'])->toBe('ZCMC-F-MM-04')
        ->and($html)->toContain('INVENTORY CUSTODIAN SLIP')
        ->and($html)->toContain('ICS No:')
        ->and($html)->toContain($ics->number)
        ->and($html)->toContain('1,500.00')
        ->and($html)->toContain('6,000.00')
        ->and($html)->toContain('OMIBERTO P. PABLO JR.')
        ->and($html)->toContain('SUPERVISING ADMINISTRATIVE OFFICER - MMS')
        ->and($html)->toContain('x--x--x');

    $this->actingAs($user)->get("/property-documents/documents/{$ics->id}/print")->assertOk();
});

it('prints the amount the decision snapshotted, not a later price', function () {
    $user = pprint_user();
    $item = pprint_line('60000.00', '1');
    $docs = pprint_par($user, pprint_decision($user, $item));

    $item->poItem->forceFill(['unit_price' => '70000.00'])->save();

    expect(app(PropertyPrintService::class)->build($docs['par']->fresh())['html'])->toContain('60,000.00')->not->toContain('70,000.00');
});

it('keeps a very long description on one page and says that it was cut', function () {
    $user = pprint_user();
    $item = pprint_line('60000.00', '1');
    $item->poItem->forceFill(['description' => implode(' ', array_fill(0, 900, 'wordy'))])->save();
    $docs = pprint_par($user, pprint_decision($user, $item));

    $built = app(PropertyPrintService::class)->pdf($docs['par']->fresh());

    expect($built['pages'])->toBe(1)->and($built['warnings'])->not->toBe([]);
});

it('refuses users without the permission of the document type', function () {
    $user = pprint_user();
    $docs = pprint_par($user, pprint_decision($user, pprint_line('60000.00')));
    $ics = pprint_ics($user, pprint_decision($user, pprint_line('1500.00')));

    $icsOnly = pprint_user(['ics.generate']);
    $parOnly = pprint_user(['par.generate']);

    $this->actingAs($icsOnly)->get("/property-documents/documents/{$docs['par']->id}/print")->assertForbidden();
    $this->actingAs($icsOnly)->get("/property-documents/documents/{$docs['sub_par']->id}/print")->assertForbidden();
    $this->actingAs($parOnly)->get("/property-documents/documents/{$ics->id}/print")->assertForbidden();
    $this->actingAs($parOnly)->get("/property-documents/documents/{$docs['par']->id}/print")->assertOk();
    $this->actingAs($icsOnly)->get("/property-documents/documents/{$ics->id}/print")->assertOk();

    $nobody = User::factory()->create();
    $nobody->assignRole('MMS Staff');
    $this->actingAs($nobody)->get("/property-documents/documents/{$docs['par']->id}/print")->assertForbidden();
});

it('refuses a voided document and a document that does not exist, and writes no audit entry for them', function () {
    $user = pprint_user();
    $ics = pprint_ics($user, pprint_decision($user, pprint_line('1500.00')));

    $this->actingAs($user)->post("/property-documents/documents/{$ics->id}/void", ['reason' => 'Wrong line chosen'])->assertSessionHasNoErrors();
    expect($ics->fresh()->status)->toBe(PropertyDocumentStatus::Voided);

    $this->actingAs($user)->get("/property-documents/documents/{$ics->id}/print")->assertForbidden();
    $this->actingAs($user)->get('/property-documents/documents/999999/print')->assertNotFound();

    expect(Activity::query()->where('event', 'property_printed')->count())->toBe(0);
});

it('requires a login', function () {
    $this->get('/property-documents/documents/1/print')->assertRedirect('/login');
});

it('uses the paper of the config', function () {
    $user = pprint_user();
    $docs = pprint_par($user, pprint_decision($user, pprint_line('60000.00')));

    config(['mms.property.print.paper' => 'bond']);
    expect(app(PropertyPrintService::class)->build($docs['par']->fresh())['paper'])->toBe('bond');

    config(['mms.property.print.paper' => 'nonsense']);
    expect(app(PropertyPrintService::class)->build($docs['par']->fresh())['paper'])->toBe('a4');
});
