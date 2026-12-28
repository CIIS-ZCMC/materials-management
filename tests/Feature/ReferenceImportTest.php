<?php

use App\Models\Inspector;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Supplier;
use App\Models\Unit;
use Illuminate\Support\Facades\File;
use Spatie\Activitylog\Models\Activity;

/*
| Steps R.1 to R.3: import of categories, units, items and suppliers. Every name here is made up.
*/

function refimp_files(array $files = []): string
{
    $folder = storage_path('framework/testing/refimp');
    File::deleteDirectory($folder);
    File::ensureDirectoryExists($folder);

    $files += [
        'categories.csv' => "name,is_equipment\nTest Supplies,no\n\"Test, Equipment\",yes\ntest supplies,no\nBad Flag,maybe\n",
        'units.csv' => "name,hold_reason\nTestbox,\nTestpiece,\nTESTBOX,\nTestmetre,waiting for an answer\n",
        'unit-aliases.csv' => "spelling,use_unit\nTestpc,Testpiece\nnothing,\n",
        'items.csv' => "excel_row,name,category,unit\n",
        'suppliers.csv' => "excel_row,name\n",
        'inspectors.csv' => "name,position,area,groups\n",
    ];

    foreach ($files as $name => $content) {
        File::put("{$folder}/{$name}", $content);
    }

    return $folder;
}

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/refimp')));

test('a dry run reports and saves nothing', function () {
    $this->artisan('mms:import-reference', ['--dry-run' => true, '--path' => refimp_files()])
        ->expectsOutputToContain('would add: Test Supplies')
        ->expectsOutputToContain('listed twice in the file')
        ->expectsOutputToContain('waiting for an answer')
        ->assertSuccessful();

    expect(ItemCategory::query()->count())->toBe(0)
        ->and(Unit::query()->count())->toBe(0)
        ->and(Activity::query()->where('event', 'reference_imported')->count())->toBe(0);
});

test('a real run adds the good rows once, however often it runs', function () {
    $folder = refimp_files();

    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();
    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();

    expect(ItemCategory::query()->orderBy('name')->pluck('name')->all())->toBe(['Test Supplies', 'Test, Equipment'])
        ->and(ItemCategory::query()->where('name', 'Test, Equipment')->value('is_equipment'))->toBeTrue()
        ->and(Unit::query()->orderBy('name')->pluck('name')->all())->toBe(['Testbox', 'Testpiece'])
        ->and(Activity::query()->where('event', 'reference_imported')->count())->toBe(1);
});

test('an existing name is left as it is', function () {
    ItemCategory::query()->create(['name' => 'TEST SUPPLIES', 'is_equipment' => true, 'is_active' => false]);

    $this->artisan('mms:import-reference', ['--path' => refimp_files()])
        ->expectsOutputToContain('differs from the file')
        ->assertSuccessful();

    $category = ItemCategory::query()->where('name', 'TEST SUPPLIES')->firstOrFail();

    expect($category->is_equipment)->toBeTrue()
        ->and($category->is_active)->toBeFalse()
        ->and(ItemCategory::query()->count())->toBe(2);
});

test('a problem in any file saves nothing', function (string $file, string $content, string $message) {
    $this->artisan('mms:import-reference', ['--path' => refimp_files([$file => $content])])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(ItemCategory::query()->count())->toBe(0)
        ->and(Unit::query()->count())->toBe(0);
})->with([
    'unknown target' => ['unit-aliases.csv', "spelling,use_unit\nTestpc,Nope\n", 'is not a unit'],
    'missing column' => ['units.csv', "name\nTestbox\n", 'has no column'],
    'not UTF-8' => ['categories.csv', "name,is_equipment\nTest \xF1,no\n", 'is not UTF-8'],
]);

function refimp_items(): string
{
    $long = str_repeat('x', 256);

    return refimp_files([
        'items.csv' => "excel_row,name,category,unit\n"
            ."2,Widget,TEST SUPPLIES,Testpc\n"
            ."3,\"Gadget, large\",\"Test, Equipment\",testbox\n"
            ."4,widget,Test Supplies,TESTPIECE\n"
            ."5,Blank Unit,Test Supplies,nothing\n"
            ."6,{$long},Test Supplies,Testbox\n"
            ."7,Held Thing,Test Supplies,Testmetre\n"
            ."8,Odd Thing,Nope,Testbox\n"
            ."9,Two Ways,Test Supplies,Testbox\n"
            ."10,Two  Ways,\"Test, Equipment\",Testbox\n"
            ."11,Unsure,Test Supplies,Testbox\n"
            ."12,Unsure,\"Test, Equipment\",Testbox\n",
        'item-choices.csv' => "name,unit,category\nTwo Ways,Testbox,\"Test, Equipment\"\n",
    ]);
}

test('items are added with the merged unit and the chosen category', function () {
    $folder = refimp_items();

    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();
    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();

    $items = Item::query()->with(['category', 'unit'])->orderBy('name')->get();

    expect($items->pluck('name')->all())->toBe(['Gadget, large', 'Two  Ways', 'Widget'])
        ->and($items->firstWhere('name', 'Widget')->unit->name)->toBe('Testpiece')
        ->and($items->firstWhere('name', 'Two  Ways')->category->name)->toBe('Test, Equipment')
        ->and(Activity::query()->where('event', 'reference_imported')->count())->toBe(1);
});

test('skipped item rows say why, also in a dry run', function () {
    $this->artisan('mms:import-reference', ['--dry-run' => true, '--path' => refimp_items()])
        ->expectsOutputToContain('row 4: widget (duplicate of row 2)')
        ->expectsOutputToContain('row 5: Blank Unit (no unit)')
        ->expectsOutputToContain('256 characters')
        ->expectsOutputToContain('row 7: Held Thing (unit Testmetre: waiting for an answer)')
        ->expectsOutputToContain('row 8: Odd Thing (unknown category Nope)')
        ->expectsOutputToContain('row 9: Two Ways (duplicate of row 10)')
        ->expectsOutputToContain('row 11: Unsure (listed more than once')
        ->assertSuccessful();

    expect(Item::query()->count())->toBe(0);
});

function refimp_suppliers(): string
{
    return refimp_files([
        'suppliers.csv' => "excel_row,name\n"
            ."2,Test Trading\n"
            ."3,TEST  TRADING\n"
            ."4,Testdepot Store\n"
            ."5,Test Depot Store\n"
            ."6,Test Donor Group\n"
            ."7,\"Test Sons, Inc.\"\n",
        'supplier-choices.csv' => "name,action,use_name\n"
            ."Testdepot Store,same_as,Test Depot Store\n"
            ."Test Donor Group,skip,\n",
    ]);
}

test('suppliers are added once, with the choices applied', function () {
    Supplier::query()->create(['name' => 'TEST SONS, INC.', 'is_active' => false]);
    $folder = refimp_suppliers();

    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();
    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();

    expect(Supplier::query()->orderBy('id')->pluck('name')->all())->toBe(['TEST SONS, INC.', 'Test Trading', 'Test Depot Store'])
        ->and(Supplier::query()->where('name', 'Test Trading')->value('address'))->toBeNull();
});

test('skipped supplier rows say why, and a dry run saves none', function () {
    $this->artisan('mms:import-reference', ['--dry-run' => true, '--path' => refimp_suppliers()])
        ->expectsOutputToContain('row 3: TEST  TRADING (listed twice in the file)')
        ->expectsOutputToContain('row 4: Testdepot Store (same supplier as Test Depot Store)')
        ->expectsOutputToContain('row 6: Test Donor Group (marked skip')
        ->assertSuccessful();

    expect(Supplier::query()->count())->toBe(0);
});

test('inspectors are added once and later edits are kept', function () {
    $folder = refimp_files(['inspectors.csv' => "name,position,area,groups\nTESTER ONE,,Test Ward,Test Group\ntester one,,Test Ward,Test Group\n"]);

    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();
    Inspector::query()->update(['area' => 'Moved Ward']);
    $this->artisan('mms:import-reference', ['--path' => $folder])->assertSuccessful();

    expect(Inspector::query()->pluck('name')->all())->toBe(['TESTER ONE'])
        ->and(Inspector::query()->value('area'))->toBe('Moved Ward')
        ->and(Inspector::query()->value('position'))->toBeNull();
});
