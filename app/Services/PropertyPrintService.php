<?php

namespace App\Services;

use App\Enums\PropertyDocumentType;
use App\Models\PropertyDocument;
use App\Support\Money;
use App\Support\Print\Fonts;
use App\Support\Print\IcsForm;
use App\Support\Print\Paper;
use App\Support\Print\ParForm;
use App\Support\Print\Renderer;
use App\Support\Quantity;
use Illuminate\Support\Str;

/**
 * Prints a PAR, a Sub-PAR or an ICS (step 6.3, CONTEXT.md decision 40 applied to the property forms).
 *
 * Only reads stored data: the document, its decision, the delivered line, its PO line and the fixed texts of
 * config/mms.php ("property.print.*" and "print.header_13"). A value the system does not hold (Fund Cluster, Property
 * Number, Inventory Item No., Est. Useful Life) prints EMPTY, nothing is invented. The PDF is generated on every
 * call and is NOT stored. The caller (PropertyPrintController) writes the audit event.
 */
final class PropertyPrintService
{
    public function __construct(private readonly Renderer $renderer) {}

    /** @return array{html: string, pages: int, warnings: list<string>, paper: string, filename: string, form: string} */
    public function build(PropertyDocument $document): array
    {
        $document->loadMissing(['decision.deliveryItem.poItem.unit', 'decision.deliveryItem.delivery']);

        $paper = Paper::get($this->paperKey());
        $fonts = new Fonts(resource_path('fonts'));
        $assets = str_replace('\\', '/', public_path('images'));
        $vm = $this->viewModel($document);

        $built = $document->type === PropertyDocumentType::Ics
            ? (new IcsForm($fonts, $assets))->build($vm, $paper)
            : (new ParForm($fonts, $assets))->build($vm, $paper);

        return [
            'html' => $built['html'],
            'pages' => $built['pages'],
            'warnings' => $built['warnings'],
            'paper' => $paper['key'],
            'filename' => trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $document->number), '-').'.pdf',
            'form' => $document->type === PropertyDocumentType::Ics ? 'ZCMC-F-MM-04' : 'ZCMC-F-MM-01',
        ];
    }

    /** @return array{pdf: string, pages: int, planned_pages: int, warnings: list<string>, paper: string, filename: string, form: string} */
    public function pdf(PropertyDocument $document): array
    {
        $built = $this->build($document);
        $made = $this->renderer->toPdf($built['html'], Paper::get($built['paper']));

        return [
            'pdf' => $made['pdf'],
            'pages' => $made['pages'],
            'planned_pages' => $built['pages'],
            'warnings' => $built['warnings'],
            'paper' => $built['paper'],
            'filename' => $built['filename'],
            'form' => $built['form'],
        ];
    }

    /** The total of the line in centavos (quantity x unit price), also for the audit record. */
    public function totalCentavos(PropertyDocument $document): int
    {
        $document->loadMissing('decision.deliveryItem');
        $item = $document->decision->deliveryItem;

        return $this->total((string) $item->quantity, (int) $document->decision->unit_price_cents);
    }

    /** "a4" (the forms are set to A4) or "bond": config property.print.paper, MMS_PROPERTY_PRINT_PAPER in .env. */
    private function paperKey(): string
    {
        $key = strtolower((string) config('mms.property.print.paper', 'a4'));

        return in_array($key, ['a4', 'bond'], true) ? $key : 'a4';
    }

    /** @return array<string, mixed> */
    private function viewModel(PropertyDocument $document): array
    {
        $decision = $document->decision;
        $item = $decision->deliveryItem;
        $line = $item->poItem;
        $kind = $document->type;
        $isIcs = $kind === PropertyDocumentType::Ics;
        $unitCost = (int) $decision->unit_price_cents; // the price the decision snapshotted

        return [
            'kind' => $kind->value,
            'title' => $kind->label().' '.$document->number,
            'number' => $document->number,
            'entity' => (string) config('mms.property.print.entity_name'),
            'header' => array_values((array) config('mms.print.header_13', [])),
            'fund_cluster' => (string) $item->delivery->fund_cluster,
            'qty' => $this->quantity((string) $item->quantity),
            'unit' => (string) $line->unit?->name,
            'description' => $this->descriptionLines($line),
            'unit_cost' => $unitCost,
            'total' => $this->total((string) $item->quantity, $unitCost),
            'date_acquired' => $item->delivery->date_received?->format('m/d/Y') ?? '',
            'property_no' => '',
            'inventory_no' => '',
            'useful_life' => '',
            'user' => ['name' => (string) $document->user_name, 'position' => (string) $document->user_position],
            'issuer' => [
                'name' => (string) config('mms.property.print.'.($isIcs ? 'ics_issuer' : 'par_issuer').'.name'),
                'title' => (string) config('mms.property.print.'.($isIcs ? 'ics_issuer' : 'par_issuer').'.title'),
            ],
            'footer' => (string) config('mms.property.print.footer_'.($isIcs ? 'ics' : 'par')),
        ];
    }

    private function total(string $quantity, int $unitCents): int
    {
        return (int) round(Quantity::thousandths($quantity) * $unitCents / 1000);
    }

    /** "1.000" -> "1", "2.500" -> "2.5", "1500.000" -> "1,500". */
    private function quantity(string $quantity): string
    {
        $q = str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
        [$int, $dec] = array_pad(explode('.', $q, 2), 2, null);

        return number_format((int) $int).($dec !== null ? '.'.$dec : '');
    }

    /**
     * The description of the line: its name, then only the values that were typed on the PO line.
     *
     * @return list<string>
     */
    private function descriptionLines(\App\Models\PoItem $line): array
    {
        $out = [(string) $line->description];

        foreach (['Brand: ' => $line->brand, 'Manufacturer: ' => $line->manufacturer, 'Country of Origin: ' => $line->country_of_origin] as $label => $value) {
            if (filled($value)) {
                $out[] = $label.Str::of((string) $value)->squish();
            }
        }

        if (filled($line->specifications)) {
            $out[] = Str::of((string) $line->specifications)->squish()->toString();
        }

        return $out;
    }
}
