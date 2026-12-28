<?php

namespace App\Services;

use App\Models\Inspector;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Supplier;
use App\Models\Unit;
use App\Support\Audit;
use App\Support\ImportCsv;
use App\Support\ItemImportPlan;
use App\Support\SupplierImportPlan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports the real reference data from CSV files that are NOT in Git.
 * Categories, units, items, suppliers and inspectors.
 *
 * Rules: a name that is already in the database is left exactly as it is (so the command is safe
 * to run twice), nothing is fixed silently, and every skipped row comes with its reason.
 * All files are read and checked before anything is written.
 */
class ReferenceImportService
{
    private const MAX_NAME = 255;

    /**
     * @return array{
     *     sections: array<string, array{added: list<string>, existing: list<string>, skipped: list<array{0: string, 1: string}>, notes: list<string>}>,
     *     merged: list<array{0: string, 1: string}>
     * }
     */
    public function run(string $folder, bool $dryRun): array
    {
        $folder = rtrim($folder, '/\\');

        $categories = ImportCsv::read($folder.'/categories.csv', ['name', 'is_equipment']);
        $units = ImportCsv::read($folder.'/units.csv', ['name', 'hold_reason']);
        $merged = $this->unitAliases(ImportCsv::read($folder.'/unit-aliases.csv', ['spelling', 'use_unit']), $units);

        $items = ImportCsv::read($folder.'/items.csv', ['excel_row', 'name', 'category', 'unit']);
        $choices = is_file($folder.'/item-choices.csv')
            ? ImportCsv::read($folder.'/item-choices.csv', ['name', 'unit', 'category'])
            : [];
        $aliases = ImportCsv::read($folder.'/unit-aliases.csv', ['spelling', 'use_unit']);

        $suppliers = ImportCsv::read($folder.'/suppliers.csv', ['excel_row', 'name']);
        $supplierChoices = $this->supplierChoices($folder);
        $inspectors = ImportCsv::read($folder.'/inspectors.csv', ['name', 'position', 'area', 'groups']);

        $work = function () use ($categories, $units, $items, $choices, $aliases, $suppliers, $supplierChoices, $inspectors, $merged, $dryRun): array {
            $result = [
                'sections' => [
                    'Categories' => $this->categories($categories, $dryRun),
                    'Units' => $this->units($units, $dryRun),
                    'Items' => $this->items($items, $categories, $units, $aliases, $choices, $dryRun),
                    'Suppliers' => $this->suppliers($suppliers, $supplierChoices, $dryRun),
                    'Inspectors' => $this->inspectors($inspectors, $dryRun),
                ],
                'merged' => $merged,
            ];

            $counts = array_map(fn (array $section) => count($section['added']), $result['sections']);

            if (! $dryRun && array_sum($counts) > 0) {
                Audit::log(
                    event: 'reference_imported',
                    description: "Imported reference data: {$counts['Categories']} categories, {$counts['Units']} units, {$counts['Items']} items, {$counts['Suppliers']} suppliers, {$counts['Inspectors']} inspectors",
                    extra: ['added' => $counts],
                );
            }

            return $result;
        };

        return $dryRun ? $work() : DB::transaction($work);
    }

    /**
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @return array{added: list<string>, existing: list<string>, skipped: list<array{0: string, 1: string}>, notes: list<string>}
     */
    private function categories(array $rows, bool $dryRun): array
    {
        $out = ['added' => [], 'existing' => [], 'skipped' => [], 'notes' => []];
        $known = ItemCategory::query()->get()->keyBy(fn (ItemCategory $c) => ImportCsv::key($c->name));
        $seen = [];

        foreach ($rows as ['line' => $line, 'values' => $row]) {
            $name = $row['name'];
            $flag = mb_strtolower($row['is_equipment']);
            $reason = $this->nameProblem($name, $seen);

            if ($reason === null && ! in_array($flag, ['yes', 'no'], true)) {
                $reason = 'is_equipment must be yes or no';
            }

            if ($reason !== null) {
                $out['skipped'][] = [$name === '' ? "line {$line}" : $name, $reason];

                continue;
            }

            $seen[ImportCsv::key($name)] = true;
            $existing = $known->get(ImportCsv::key($name));

            if ($existing !== null) {
                $out['existing'][] = $name;

                if ($existing->is_equipment !== ($flag === 'yes')) {
                    $out['notes'][] = "{$name}: the equipment mark in the database differs from the file. Left as it is.";
                }

                continue;
            }

            if (! $dryRun) {
                ItemCategory::query()->create(['name' => $name, 'is_equipment' => $flag === 'yes', 'is_active' => true]);
            }

            $out['added'][] = $flag === 'yes' ? "{$name} (equipment)" : $name;
        }

        return $out;
    }

    /**
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @return array{added: list<string>, existing: list<string>, skipped: list<array{0: string, 1: string}>, notes: list<string>}
     */
    private function units(array $rows, bool $dryRun): array
    {
        $out = ['added' => [], 'existing' => [], 'skipped' => [], 'notes' => []];
        $known = Unit::query()->pluck('name')->mapWithKeys(fn (string $name) => [ImportCsv::key($name) => true]);
        $seen = [];

        foreach ($rows as ['line' => $line, 'values' => $row]) {
            $name = $row['name'];
            $reason = $row['hold_reason'] !== '' ? $row['hold_reason'] : $this->nameProblem($name, $seen);

            if ($reason !== null) {
                $out['skipped'][] = [$name === '' ? "line {$line}" : $name, $reason];

                continue;
            }

            $seen[ImportCsv::key($name)] = true;

            if ($known->has(ImportCsv::key($name))) {
                $out['existing'][] = $name;

                continue;
            }

            if (! $dryRun) {
                Unit::query()->create(['name' => $name, 'is_active' => true]);
            }

            $out['added'][] = $name;
        }

        return $out;
    }

    /**
     * Runs after categories() and units(), so a real run finds them in the database. A dry run has
     * not saved them, so the good rows of their files count as available too.
     *
     * @param  list<array{line: int, values: array<string, string>}>  $items
     * @param  list<array{line: int, values: array<string, string>}>  $categoryRows
     * @param  list<array{line: int, values: array<string, string>}>  $unitRows
     * @param  list<array{line: int, values: array<string, string>}>  $aliasRows
     * @param  list<array{line: int, values: array<string, string>}>  $choiceRows
     * @return array{added: list<string>, existing: list<string>, skipped: list<array{0: string, 1: string}>, notes: list<string>}
     */
    private function items(array $items, array $categoryRows, array $unitRows, array $aliasRows, array $choiceRows, bool $dryRun): array
    {
        $categoryIds = [];
        $categories = [];

        foreach (ItemCategory::query()->get(['id', 'name']) as $category) {
            $categoryIds[ImportCsv::key($category->name)] = $category->id;
            $categories[ImportCsv::key($category->name)] = $category->name;
        }

        $unitIds = [];
        $units = [];

        foreach (Unit::query()->get(['id', 'name']) as $unit) {
            $unitIds[ImportCsv::key($unit->name)] = $unit->id;
            $units[ImportCsv::key($unit->name)] = $unit->name;
        }

        $held = [];

        foreach ($unitRows as ['values' => $row]) {
            if ($row['hold_reason'] !== '') {
                $held[ImportCsv::key($row['name'])] = $row['hold_reason'];
            } elseif ($row['name'] !== '') {
                $units += [ImportCsv::key($row['name']) => $row['name']];
            }
        }

        foreach ($categoryRows as ['values' => $row]) {
            if ($row['name'] !== '' && in_array(mb_strtolower($row['is_equipment']), ['yes', 'no'], true)) {
                $categories += [ImportCsv::key($row['name']) => $row['name']];
            }
        }

        $aliases = [];

        foreach ($aliasRows as ['values' => $row]) {
            $aliases[ImportCsv::key($row['spelling'])] = $row['use_unit'];
        }

        $choices = [];

        foreach ($choiceRows as ['values' => $row]) {
            $choices[ImportCsv::key($row['name']).'|'.ImportCsv::key($row['unit'])] = $row['category'];
        }

        $existing = [];

        foreach (Item::query()->with(['category:id,name', 'unit:id,name'])->lazyById(1000) as $item) {
            $existing[ImportCsv::key($item->name).'|'.ImportCsv::key($item->unit->name)] = $item->category->name;
        }

        $plan = ItemImportPlan::build($items, $categories, $units, $held, $aliases, $choices, $existing);

        if (! $dryRun) {
            foreach ($plan['add'] as $row) {
                Item::query()->create([
                    'name' => $row['name'],
                    'category_id' => $categoryIds[ImportCsv::key($row['category'])],
                    'unit_id' => $unitIds[ImportCsv::key($row['unit'])],
                    'is_active' => true,
                ]);
            }
        }

        return [
            'added' => array_column($plan['add'], 'name'),
            'existing' => $plan['existing'],
            'skipped' => $plan['skipped'],
            'notes' => $plan['notes'],
        ];
    }

    /**
     * @return array<string, array{action: string, use_name: string}>
     */
    private function supplierChoices(string $folder): array
    {
        $path = $folder.'/supplier-choices.csv';
        $choices = [];

        if (! is_file($path)) {
            return $choices;
        }

        foreach (ImportCsv::read($path, ['name', 'action', 'use_name']) as ['line' => $line, 'values' => $row]) {
            $action = mb_strtolower($row['action']);

            if ($action !== 'skip' && ($action !== 'same_as' || $row['use_name'] === '')) {
                throw new RuntimeException("supplier-choices.csv line {$line}: action must be skip, or same_as with a use_name.");
            }

            $choices[ImportCsv::key($row['name'])] = ['action' => $action, 'use_name' => $row['use_name']];
        }

        return $choices;
    }

    /**
     * Names only: the source has no address, TIN or contact, and none is made up.
     *
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @param  array<string, array{action: string, use_name: string}>  $choices
     * @return array{added: list<string>, existing: list<string>, skipped: list<array{0: string, 1: string}>, notes: list<string>}
     */
    private function suppliers(array $rows, array $choices, bool $dryRun): array
    {
        $existing = [];

        foreach (Supplier::query()->pluck('name') as $name) {
            $existing[ImportCsv::key($name)] = true;
        }

        $plan = SupplierImportPlan::build($rows, $choices, $existing);

        if (! $dryRun) {
            foreach ($plan['add'] as $name) {
                Supplier::query()->create(['name' => $name, 'is_active' => true]);
            }
        }

        return ['added' => $plan['add'], 'existing' => $plan['existing'], 'skipped' => $plan['skipped'], 'notes' => []];
    }

    /**
     * A name already on the list is left as it is, so edits made on screen are never overwritten.
     *
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @return array{added: list<string>, existing: list<string>, skipped: list<array{0: string, 1: string}>, notes: list<string>}
     */
    private function inspectors(array $rows, bool $dryRun): array
    {
        $out = ['added' => [], 'existing' => [], 'skipped' => [], 'notes' => []];
        $known = Inspector::query()->pluck('name')->mapWithKeys(fn (string $name) => [ImportCsv::key($name) => true]);
        $seen = [];

        foreach ($rows as ['line' => $line, 'values' => $row]) {
            $name = $row['name'];
            $reason = $this->nameProblem($name, $seen);

            if ($reason !== null) {
                $out['skipped'][] = [$name === '' ? "line {$line}" : $name, $reason];

                continue;
            }

            $seen[ImportCsv::key($name)] = true;

            if ($known->has(ImportCsv::key($name))) {
                $out['existing'][] = $name;

                continue;
            }

            if (! $dryRun) {
                Inspector::query()->create([
                    'name' => $name,
                    'position' => $row['position'] ?: null,
                    'area' => $row['area'] ?: null,
                    'groups' => $row['groups'] ?: null,
                    'is_active' => true,
                ]);
            }

            $out['added'][] = $name;
        }

        return $out;
    }

    /**
     * @param  array<string, bool>  $seen
     */
    private function nameProblem(string $name, array $seen): ?string
    {
        return match (true) {
            $name === '' => 'no name',
            mb_strlen($name) > self::MAX_NAME => 'name is longer than '.self::MAX_NAME.' characters',
            isset($seen[ImportCsv::key($name)]) => 'listed twice in the file',
            default => null,
        };
    }

    /**
     * Spellings used by items that mean another unit. An empty use_unit means "no unit".
     * This checks and reports them; items() applies them.
     *
     * @param  list<array{line: int, values: array<string, string>}>  $aliases
     * @param  list<array{line: int, values: array<string, string>}>  $units
     * @return list<array{0: string, 1: string}>
     */
    private function unitAliases(array $aliases, array $units): array
    {
        $usable = [];

        foreach ($units as ['values' => $unit]) {
            if ($unit['hold_reason'] === '') {
                $usable[ImportCsv::key($unit['name'])] = true;
            }
        }

        $merged = [];

        foreach ($aliases as ['line' => $line, 'values' => $row]) {
            $spelling = $row['spelling'];
            $target = $row['use_unit'];

            if ($spelling === '') {
                throw new RuntimeException("unit-aliases.csv line {$line}: no spelling.");
            }

            if (isset($usable[ImportCsv::key($spelling)])) {
                throw new RuntimeException("unit-aliases.csv line {$line}: \"{$spelling}\" is also a unit in units.csv. Keep it in one file only.");
            }

            if ($target !== '' && ! isset($usable[ImportCsv::key($target)])) {
                throw new RuntimeException("unit-aliases.csv line {$line}: \"{$target}\" is not a unit in units.csv.");
            }

            $merged[] = [$spelling, $target === '' ? '(blank: no unit)' : $target];
        }

        return $merged;
    }
}
