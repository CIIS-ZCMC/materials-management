<?php

namespace App\Support;

use RuntimeException;

/**
 * Reads one CSV file of the reference data import. The first line holds the column names.
 * The file must be UTF-8; a file saved in another encoding is refused, never guessed at.
 */
final class ImportCsv
{
    /**
     * @param  list<string>  $columns  columns the file must have
     * @return list<array{line: int, values: array<string, string>}> blank lines are left out
     */
    public static function read(string $path, array $columns): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("File not found: {$path}");
        }

        $text = (string) file_get_contents($path);

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException(basename($path).' is not UTF-8. In Excel, use Save As and choose "CSV UTF-8".');
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text);
        rewind($stream);

        $header = array_map(fn ($value) => trim((string) $value), fgetcsv($stream, null, ',', '"', '') ?: []);
        $missing = array_diff($columns, $header);

        if ($missing !== []) {
            fclose($stream);

            throw new RuntimeException(basename($path).' has no column: '.implode(', ', $missing));
        }

        $rows = [];
        $line = 1; // counts records; the same as the line number while no cell holds a line break

        while (($record = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $line++;
            $values = [];

            foreach ($header as $index => $column) {
                $values[$column] = trim((string) ($record[$index] ?? ''));
            }

            if (implode('', $values) !== '') {
                $rows[] = ['line' => $line, 'values' => $values];
            }
        }

        fclose($stream);

        return $rows;
    }

    /**
     * The key two spellings are compared by: capitals and extra spaces do not matter.
     */
    public static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }
}
