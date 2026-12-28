<?php

namespace App\Support;

/**
 * Decides, without touching the database, what happens to every row of suppliers.csv.
 *
 * supplier-choices.csv can say "skip" (do not import that name) or "same_as" (the name is
 * another spelling of use_name, which is the one kept).
 */
final class SupplierImportPlan
{
    private const MAX_NAME = 255;

    /**
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @param  array<string, array{action: string, use_name: string}>  $choices  name key => choice
     * @param  array<string, bool>  $existing  name keys already in the database
     * @return array{add: list<string>, existing: list<string>, skipped: list<array{0: string, 1: string}>}
     */
    public static function build(array $rows, array $choices, array $existing): array
    {
        $out = ['add' => [], 'existing' => [], 'skipped' => []];
        $names = [];

        foreach ($rows as ['values' => $row]) {
            $names[ImportCsv::key($row['name'])] = true;
        }

        $seen = [];

        foreach ($rows as ['line' => $line, 'values' => $row]) {
            $name = $row['name'];
            $label = 'row '.($row['excel_row'] !== '' ? $row['excel_row'] : $line).': '.mb_substr($name, 0, 70);
            $key = ImportCsv::key($name);
            $choice = $choices[$key] ?? null;

            // Another spelling is dropped when the kept one is in the file too; otherwise the
            // kept spelling is added in its place.
            if ($choice !== null && $choice['action'] === 'same_as') {
                if (isset($names[ImportCsv::key($choice['use_name'])])) {
                    $out['skipped'][] = [$label, "same supplier as {$choice['use_name']}"];

                    continue;
                }

                $name = $choice['use_name'];
                $key = ImportCsv::key($name);
            }

            $reason = match (true) {
                $name === '' => 'no name',
                $choice !== null && $choice['action'] === 'skip' => 'marked skip in supplier-choices.csv',
                mb_strlen($name) > self::MAX_NAME => 'name is longer than '.self::MAX_NAME.' characters',
                isset($seen[$key]) => 'listed twice in the file',
                default => null,
            };

            if ($reason !== null) {
                $out['skipped'][] = [$label, $reason];

                continue;
            }

            $seen[$key] = true;

            if (isset($existing[$key])) {
                $out['existing'][] = $name;
            } else {
                $out['add'][] = $name;
            }
        }

        return $out;
    }
}
