<?php

namespace App\Console\Commands;

use App\Services\ReferenceImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ImportReferenceData extends Command
{
    protected $signature = 'mms:import-reference
        {--dry-run : Only report what would be added or skipped}
        {--path= : Folder with the CSV files (default: storage/app/private/import)}';

    protected $description = 'Import the real categories, units, items, suppliers and inspectors from CSV files that are not in Git';

    public function handle(ReferenceImportService $import): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $folder = $this->option('path') ?: storage_path('app/private/import');

        $this->line('Database: '.DB::connection()->getDatabaseName());
        $this->line($dryRun ? 'DRY RUN: nothing will be saved.' : 'Importing.');

        try {
            $result = $import->run($folder, $dryRun);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            $this->line('Nothing was saved.');

            return self::FAILURE;
        }

        foreach ($result['sections'] as $title => $section) {
            $this->newLine();
            $this->info($title);

            // Long lists would flood the screen; the table below has their count.
            foreach (in_array($title, ['Items', 'Suppliers', 'Inspectors'], true) ? [] : $section['added'] as $name) {
                $this->line(($dryRun ? '  would add: ' : '  added: ').$name);
            }

            foreach ($section['skipped'] as [$name, $reason]) {
                $this->warn("  skipped: {$name} ({$reason})");
            }

            foreach ($section['notes'] as $note) {
                $this->warn("  note: {$note}");
            }
        }

        $this->newLine();
        $this->info('Unit spellings merged for items');

        foreach ($result['merged'] as [$from, $to]) {
            $this->line("  {$from} -> {$to}");
        }

        $this->newLine();
        $this->table(
            ['', $dryRun ? 'Would add' : 'Added', 'Already there', 'Skipped'],
            array_map(
                fn (string $title, array $s) => [$title, count($s['added']), count($s['existing']), count($s['skipped'])],
                array_keys($result['sections']),
                array_values($result['sections']),
            ),
        );

        return self::SUCCESS;
    }
}
