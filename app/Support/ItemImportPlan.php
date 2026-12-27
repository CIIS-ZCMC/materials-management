<?php

namespace App\Support;

/**
 * Decides, without touching the database, what happens to every row of items.csv.
 *
 * Two rows are the same item when the name and the unit match (capitals and extra spaces do not
 * matter). The first one is kept, unless item-choices.csv says which category wins.
 */
final class ItemImportPlan
{
    private const MAX_NAME = 255;

    /**
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @param  array<string, string>  $categories  key => name as it is (or will be) in the database
     * @param  array<string, string>  $units  key => name as it is (or will be) in the database
     * @param  array<string, string>  $held  unit key => why the unit is not imported yet
     * @param  array<string, string>  $aliases  spelling key => unit to use ('' = no unit)
     * @param  array<string, string>  $choices  item key => category to keep
     * @param  array<string, string>  $existing  item key => category name in the database
     * @return array{
     *     add: list<array{name: string, category: string, unit: string}>,
     *     existing: list<string>,
     *     skipped: list<array{0: string, 1: string}>,
     *     notes: list<string>
     * }
     */
    public static function build(array $rows, array $categories, array $units, array $held, array $aliases, array $choices, array $existing): array
    {
        $out = ['add' => [], 'existing' => [], 'skipped' => [], 'notes' => []];
        $groups = [];

        foreach ($rows as ['line' => $line, 'values' => $row]) {
            $name = $row['name'];
            $where = 'row '.($row['excel_row'] !== '' ? $row['excel_row'] : $line);
            $label = $where.': '.(mb_strlen($name) > 70 ? mb_substr($name, 0, 70).'...' : $name);

            $unitKey = ImportCsv::key($row['unit']);

            if (array_key_exists($unitKey, $aliases)) {
                $unitKey = ImportCsv::key($aliases[$unitKey]);
            }

            $categoryKey = ImportCsv::key($row['category']);

            $reason = match (true) {
                $name === '' => 'no name',
                mb_strlen($name) > self::MAX_NAME => 'name is '.mb_strlen($name).' characters, the limit is '.self::MAX_NAME,
                $unitKey === '' => 'no unit',
                isset($held[$unitKey]) => "unit {$row['unit']}: {$held[$unitKey]}",
                ! isset($units[$unitKey]) => "unknown unit {$row['unit']}",
                ! isset($categories[$categoryKey]) => "unknown category {$row['category']}",
                default => null,
            };

            if ($reason !== null) {
                $out['skipped'][] = [$label, $reason];

                continue;
            }

            $groups[ImportCsv::key($name).'|'.$unitKey][] = [
                'label' => $label,
                'name' => $name,
                'category' => $categories[$categoryKey],
                'unit' => $units[$unitKey],
            ];
        }

        foreach ($groups as $key => $group) {
            $wanted = isset($choices[$key]) ? ImportCsv::key($choices[$key]) : null;
            $differs = count(array_unique(array_map(fn (array $r) => ImportCsv::key($r['category']), $group))) > 1;

            $matches = $wanted === null
                ? ($differs ? [] : $group)
                : array_values(array_filter($group, fn (array $r) => ImportCsv::key($r['category']) === $wanted));

            if ($matches === []) {
                foreach ($group as $row) {
                    $out['skipped'][] = [$row['label'], $wanted === null
                        ? 'listed more than once with different categories; add your choice to item-choices.csv'
                        : "item-choices.csv asks for category {$choices[$key]}, which no such row has"];
                }

                continue;
            }

            $keep = $matches[0];

            foreach ($group as $row) {
                if ($row['label'] !== $keep['label']) {
                    $out['skipped'][] = [$row['label'], 'duplicate of '.strstr($keep['label'], ':', true)];
                }
            }

            if (isset($existing[$key])) {
                $out['existing'][] = $keep['name'];

                if (ImportCsv::key($existing[$key]) !== ImportCsv::key($keep['category'])) {
                    $out['notes'][] = "{$keep['label']}: the database has category {$existing[$key]}. Left as it is.";
                }

                continue;
            }

            $out['add'][] = ['name' => $keep['name'], 'category' => $keep['category'], 'unit' => $keep['unit']];
        }

        return $out;
    }
}
