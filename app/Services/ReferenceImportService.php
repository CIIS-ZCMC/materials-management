<?php

namespace App\Services;

use App\Models\ItemCategory;
use App\Models\Unit;
use App\Support\Audit;
use App\Support\ImportCsv;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports the real reference data from CSV files that are NOT in Git.
 * Part 1: categories and units (items and suppliers come in later parts).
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

        $work = function () use ($categories, $units, $merged, $dryRun): array {
            $result = [
                'sections' => [
                    'Categories' => $this->categories($categories, $dryRun),
                    'Units' => $this->units($units, $dryRun),
                ],
                'merged' => $merged,
            ];

            $counts = array_map(fn (array $section) => count($section['added']), $result['sections']);

            if (! $dryRun && array_sum($counts) > 0) {
                Audit::log(
                    event: 'reference_imported',
                    description: "Imported reference data: {$counts['Categories']} categories, {$counts['Units']} units",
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
     * Part 1 only checks and reports them; the items import (part 2) applies them.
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
