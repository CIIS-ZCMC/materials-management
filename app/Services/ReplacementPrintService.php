<?php

namespace App\Services;

use App\Enums\ReplacementStatus;
use App\Models\ReplacementItem;
use App\Models\ReplacementRequest;
use App\Support\DisplayTime;
use App\Support\Print\Fonts;
use App\Support\Print\Paper;
use App\Support\Print\PullOutForm;
use App\Support\Print\Renderer;
use App\Support\Quantity;

/**
 * Prints the Pull-Out Form of a replacement request (step 8.2b). Only reads stored data and the fixed texts of
 * config/mms.php ("replacement.print.*", "print.header_13"). The PDF is generated on every call and is NOT stored (decision 40);
 * the caller (ReplacementPrintController) writes the audit event. Items already replaced are left off.
 */
final class ReplacementPrintService
{
    public function __construct(private readonly Renderer $renderer) {}

    /** @return array{html: string, pages: int, warnings: list<string>, paper: string, filename: string, items: int} */
    public function build(ReplacementRequest $request): array
    {
        $request->loadMissing(['purchaseOrder.supplier', 'items.deliveryItem.delivery', 'items.deliveryItem.poItem.unit']);

        $paper = Paper::get($this->paperKey());
        $fonts = new Fonts(resource_path('fonts'));
        $assets = str_replace('\\', '/', public_path('images'));
        $vm = $this->viewModel($request);
        $built = (new PullOutForm($fonts, $assets))->build($vm, $paper);

        return [
            'html' => $built['html'],
            'pages' => $built['pages'],
            'warnings' => $built['warnings'],
            'paper' => $paper['key'],
            'filename' => 'pull-out-form-'.trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $request->purchaseOrder->po_number), '-').'-'.$request->id.'.pdf',
            'items' => count($vm['items']),
        ];
    }

    /** @return array{pdf: string, pages: int, planned_pages: int, warnings: list<string>, paper: string, filename: string, items: int} */
    public function pdf(ReplacementRequest $request): array
    {
        $built = $this->build($request);
        $made = $this->renderer->toPdf($built['html'], Paper::get($built['paper']));

        return [
            'pdf' => $made['pdf'],
            'pages' => $made['pages'],
            'planned_pages' => $built['pages'],
            'warnings' => $built['warnings'],
            'paper' => $built['paper'],
            'filename' => $built['filename'],
            'items' => $built['items'],
        ];
    }

    private function paperKey(): string
    {
        $key = strtolower((string) config('mms.replacement.print.paper', 'a4'));

        return in_array($key, ['a4', 'bond'], true) ? $key : 'a4';
    }

    /** @return array<string, mixed> */
    private function viewModel(ReplacementRequest $request): array
    {
        $po = $request->purchaseOrder;
        $config = (array) config('mms.replacement.print', []);

        $items = $request->items
            ->filter(fn (ReplacementItem $item) => $item->status === ReplacementStatus::ForReplacement)
            ->map(function (ReplacementItem $item): array {
                $row = $item->deliveryItem;
                $line = $row?->poItem;

                return [
                    'qty' => $this->quantity((string) $item->quantity),
                    'unit' => (string) $line?->unit?->name,
                    'description' => (string) ($line?->description ?? ''),
                    'iar' => (string) ($row?->delivery?->iar_number ?? ''),
                    'remarks' => (string) ($item->remarks ?? ''),
                ];
            })
            ->values()
            ->all();

        $on = $request->pull_out_completed_at?->copy()->setTimezone(DisplayTime::timezone());

        return [
            'title' => (string) ($config['title'] ?? 'PULL-OUT FORM'),
            'doc_title' => 'Pull-Out Form PO '.$po->po_number,
            'header' => array_values((array) config('mms.print.header_13', [])),
            'entity' => (string) ($config['entity_name'] ?? ''),
            'form_number' => (string) ($config['form_number'] ?? ''),
            'provisional' => (bool) ($config['provisional_mark'] ?? true),
            'provisional_text' => (string) ($config['provisional_text'] ?? ''),
            'statement' => (string) ($config['statement'] ?? ''),
            'released_by' => ['name' => (string) ($config['released_by']['name'] ?? ''), 'title' => (string) ($config['released_by']['title'] ?? '')],
            'noted_by' => ['name' => (string) ($config['noted_by']['name'] ?? ''), 'title' => (string) ($config['noted_by']['title'] ?? '')],
            'max_rows' => max(4, (int) ($config['max_rows'] ?? 14)),
            'supplier' => (string) ($po->supplier?->name ?? ''),
            'po_number' => (string) $po->po_number,
            'date' => $on?->format('m/d/Y') ?? '',
            'reference' => 'Replacement request #'.$request->id,
            'reason' => (string) $request->reason,
            'items' => $items,
        ];
    }

    /** "5.000" -> "5", "2.500" -> "2.5", "1500.000" -> "1,500". */
    private function quantity(string $quantity): string
    {
        $q = str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
        [$int, $dec] = array_pad(explode('.', $q, 2), 2, null);

        return number_format((int) $int).($dec !== null ? '.'.$dec : '');
    }
}
