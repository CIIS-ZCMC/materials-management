<?php

use App\Models\ItemCategory;
use App\Models\Unit;
use Illuminate\Support\Facades\File;
use Spatie\Activitylog\Models\Activity;

/*
| Step R.1: import of categories and units. Every name here is made up.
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
