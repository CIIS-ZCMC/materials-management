<?php

namespace Database\Seeders;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliverySignatoryRole;
use App\Enums\DeliveryStatus;
use App\Enums\IarNumberStatus;
use App\Enums\IarSeriesType;
use App\Enums\PurchaseOrderSource;
use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliverySignatory;
use App\Models\IarNumber;
use App\Models\IarSeries;
use App\Models\Inspector;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\PoChecklistItem;
use App\Models\PoDocument;
use App\Models\PoScheduleItem;
use App\Models\PurchaseOrder;
use App\Models\ReplacementItem;
use App\Models\ReplacementRequest;
use App\Models\Supplier;
use App\Models\TerminationRequest;
use App\Models\Unit;
use App\Models\User;
use App\Services\PoConsolidatedPdfService;
use App\Support\Audit;
use App\Support\DueDate;
use App\Support\PoChecklistForm;
use App\Support\PoTiming;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * DEMO DATA ONLY. Refuses to run in production.
 * Run it after the reference import (php artisan mms:import-reference, or SupplierSeeder and CatalogSeeder) and
 * DummyUserSeeder. Suppliers, items and inspectors are picked from the DATABASE, so no real name is written in this file.
 * The PO numbers, quantities, prices and every other person are made up.
 *
 * AGED_DELIVERY_DAYS adds one unpaid, fully delivered PO per entry for the 60-day payment monitoring card (decision 91):
 * past 60 days: 4, day 45 to 60: 5, and one 30-day delivery that must NOT be listed. All other deliveries are dated
 * within the last 40 days, so the card shows exactly those numbers.
 * Skips itself when purchase orders already exist (use migrate:fresh --seed).
 *
 * 100 POs shaped like the sample sheet (60 until 2026-12-18), over all 8 statuses, with due dates in
 * the past and the future so overdue and past-grace cases can be tested later.
 * Status and closed_at are written directly because this is seed data; real
 * changes go through StatusTransition::apply().
 *
 * Step 4.5: every PO also gets P.R. no., CAF no., a mode of procurement and sometimes a
 * free-text line; catalog lines get the stock number, and medical lines brand, manufacturer
 * and country of origin (other lines sometimes a specification text).
 *
 * Step 3.3c: every fourth PO that has dates also gets a split of each line's quantity per delivery
 * column (the first column "within the delivery term" plus one per date; zeros included), built so
 * it follows the real rules: every line adds up exactly and every date delivers something.
 *
 * Step 8.1a: every PO seeded in a termination status also gets its termination request (Flow A), so no PO sits in
 * such a status without one (the PO page could not move it on otherwise):
 *   for_termination_approval  a request sent for approval (stage "Waiting for approval")
 *   for_termination           an approved request (stage "Approved"; step 8.1b continues from here)
 *   cancelled / terminated    a finalized request with the matching outcome (the 8.1b columns, filled the simple way)
 * Dates follow the request: received a few days after the due date, then verified, sent and decided on the next days.
 *
 * Step 8.2a: DELIVERIES (demo data only). Every verified PO is given one of the DELIVERY_SCENARIOS in turn (ten, 2026-12-18: also one fully delivered in a single delivery and one with two partial deliveries), so the screens that
 * depend on delivered goods have something to show: a PO with nothing delivered, a delivery still "For uploading", a
 * delivery with complete documents but no quantities yet, a partly delivered PO, a fully delivered PO (two deliveries), a voided
 * delivery next to a real one, and a partly delivered PO with a replacement request. The POs "for termination approval" and
 * "for termination" also get one partial delivery (delivered but unpaid), the "for termination" ones with a replacement request.
 * Each delivery has an IAR number taken from the real counter (iar_numbers), inspectors and an end-user, an amount that matches
 * the delivered rows, and (when complete) small dummy PDFs for DR, IAR and OR on the private disk. Written directly because this
 * is seed data; real changes go through DeliveryService, DeliveryItemService and ReplacementRequestService.
 * Nothing is paid: no payment review or DV is seeded, so a fully delivered PO stays open.
 *
 * Step 4.8 (2026-12-18): what PROCUREMENT did on every PO, so the PO pages have something to show from the first screen.
 *   - Documents: every PO except the drafts "not emailed yet" gets a dummy PO Bundle (2 to 4 pages, uploaded by Dummy Procurement);
 *     some also get a Supplier Document Checklist or a Supporting Document, and some uploaded or returned POs also carry a VOIDED
 *     wrong file with its reason. The files are real small PDFs on the private disk; the combined PDF is then built the normal way
 *     (PoConsolidatedPdfService, needs qpdf; when qpdf is missing the PO just shows "not built yet" and Rebuild works later).
 *   - History: a "Draft to Uploaded" entry (and "Uploaded to Verified" where it applies) for every submitted PO; every returned PO
 *     (status escalated, now "Returned to Procurement") has the Reviewer's reason and what needs correcting, dated now, so Dummy
 *     Procurement sees "PO returned to you" in What's new.
 *   - Supplier papers checklist (step 4.8b): marked by Procurement on draft, uploaded, returned, verified and termination POs. Every
 *     fifth is left half-marked (the soft "x of y required marked"), some uploaded POs have a paper the Reviewer changed to Missing,
 *     some verified POs have a paper that Procurement updated after verification (with its reason).
 *
 * Due-date bands are approximate: with term_counting = "working" the due date
 * can land a day or two before the band's target.
 *   due_in_10_45 / due_in_1_3 ... days from today
 *   due_today
 *   late_1_3 / late_4_7 / late_12_60 ... days past due (12+ is past any grace period of 3 to 7)
 *   none ... no due date (a draft not emailed yet, or a donation/contract)
 */
class PurchaseOrderSeeder extends Seeder
{
    /** status => [due-date band => how many POs]. 100 in total. */
    private const PLAN = [
        'draft' => ['none' => 5, 'due_in_10_45' => 3],
        'uploaded' => ['due_in_10_45' => 5, 'due_in_1_3' => 3, 'late_1_3' => 2, 'late_4_7' => 1, 'late_12_60' => 3],
        'escalated' => ['due_in_10_45' => 3, 'due_in_1_3' => 2, 'late_1_3' => 1, 'late_12_60' => 2],
        'verified' => [
            'due_in_10_45' => 12, 'due_in_1_3' => 6, 'due_today' => 3,
            'late_1_3' => 5, 'late_4_7' => 5, 'late_12_60' => 9, 'none' => 7,
        ],
        'for_termination_approval' => ['late_12_60' => 6],
        'for_termination' => ['late_12_60' => 5],
        'cancelled' => ['due_in_10_45' => 2, 'late_1_3' => 2, 'late_12_60' => 3],
        'terminated' => ['late_12_60' => 5],
    ];

    private const AGED_DELIVERY_DAYS = [75, 68, 63, 61, 60, 55, 50, 46, 45, 30];

    /** Step 8.2a: what a verified PO gets, in turn (see the class comment). */
    private const DELIVERY_SCENARIOS = [
        'none', 'uploading', 'awaiting_items', 'partial', 'full_two', 'partial_voided', 'partial_replacement', 'none',
        'full_one', 'partial_two',
    ];

    private const INSPECTOR_POSITIONS = ['Pharmacist II', 'Medical Technologist III', 'Nurse III', 'Engineer II', 'Supply Officer II'];

    private const REPLACEMENT_REASONS = [
        'Boxes arrived damaged; the supplier agreed to replace them.',
        'Wrong brand delivered, not the one in the PO.',
        'Items are near expiry; the end-user did not accept them.',
        'Units failed the inspection (defective).',
    ];

    /** Donation and contract style numbers (no PO date, emailed date or term in the sheet). */
    private const SPECIAL_NUMBERS = [
        'DRF NO. 2026-11-901', 'DRF NO. 2026-11-902', 'CONTRACT 26-001',
        'DRF NO. 2026-12-903', 'DRF NO. 2026-12-904', 'CONTRACT 26-002', 'CONTRACT 26-003',
    ];

    /** BizBox lines that are not in our catalog: description => [category name, unit name, unit price]. */
    private const BIZBOX_LINES = [
        'Activated Partial Prothrombin Time' => ['Reagent:Laboratory', 'Box', 260.00],
        'Fibrinogen' => ['Reagent:Laboratory', 'Box', 260.00],
        'Prothrombin Time w/ INR' => ['Reagent:Laboratory', 'Box', 280.00],
        'Battery' => ['Equipment:Medical', 'Unit', 55000.00],
        'T-shirt with Collar' => ['Supply:Linen and Laundry', 'Piece', 488.00],
        'High Back Chair' => ['Furniture and Fixture', 'Unit', 5545.00],
    ];

    /** Categories whose lines print brand, manufacturer and country of origin (like the medicines on the scans). */
    private const MEDICAL_CATEGORIES = [
        'Drug and Medicine', 'Supply:Medical', 'Supply:Laboratory', 'Supply:Dental', 'Reagent:Laboratory',
        'Medical Supplies', 'Surgical Supplies', 'Laboratory Supplies', // the demo catalog's names
    ];

    private const EXTENSION_REASONS = [
        'Supplier asked for more time: stock arriving late.',
        'Shipment delayed at the port.',
        'Manufacturer backorder, supplier sent a letter.',
        'Supplier asked for more time: partial lot not ready.',
    ];

    /** @var Collection<int, Supplier> */
    private Collection $suppliers;

    /** @var Collection<int, Item> */
    private Collection $items;

    /** @var Collection<string, int> */
    private Collection $categoryIds;

    /** @var Collection<string, int> */
    private Collection $unitIds;

    /** Step 8.1a: who asks for a termination and why (demo data only). */
    private const TERMINATION_OFFICES = ['Pharmacy', 'Laboratory', 'Radiology', 'Operating Room', 'Engineering', 'Dietary'];

    private const TERMINATION_REASONS = [
        'Supplier did not deliver after the grace period.',
        'Supplier failed to deliver the remaining items despite reminders.',
        'Items are no longer needed; the end-user withdrew the requirement.',
        'Supplier informed in writing that it cannot deliver the brand offered.',
    ];

    private ?User $reviewer = null;

    /** @var Collection<int, Inspector> The imported inspector list; empty = made-up inspectors. */
    private Collection $inspectors;

    /** Step 4.8: Dummy Procurement (uploads the PO documents and marks the checklist). Falls back to the reviewer. */
    private ?User $procurement = null;

    /** Step 4.8: [reason, what needs correcting] a returned PO gets, in turn (decision 75). */
    private const RETURN_REASONS = [
        ['Wrong supplier on the PO, please correct it.', ['details']],
        ['The BUR / OBR is missing from the PO Bundle.', ['documents']],
        ['Quantities do not match the signed PO and a page is missing.', ['details', 'documents']],
        ['The uploaded file is not the signed PO. Please replace it.', ['documents']],
        ['Please check this PO again.', []],
    ];

    /** Step 4.8: how many dummy PO files were made, how many returned POs, and how many combined PDFs could not be built. */
    private int $poFilesMade = 0;

    private int $returnsSeen = 0;

    private int $combinedFailed = 0;

    /** Step 8.2a: the Encoder (records deliveries). Falls back to the reviewer. */
    private ?User $encoder = null;

    /** Step 8.2a: how many verified POs got a delivery scenario so far. */
    private int $verifiedSeen = 0;

    /** Step 8.2b: how many replacement requests were seeded (they take the stages in turn). */
    private int $replacementSeen = 0;

    /** Step 8.2a: how many deliveries were seeded, for the message at the end. */
    private int $deliveriesMade = 0;

    /** Step 8.2a: next sort_order of the documents of each PO (po id => number). */
    private array $documentOrder = [];

    /** @var list<string> */
    private array $specialNumbers = self::SPECIAL_NUMBERS;

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Fake purchase orders cannot be seeded in production.');

            return;
        }

        if (PurchaseOrder::query()->exists()) {
            $this->command?->info('Purchase orders already exist; PurchaseOrderSeeder skipped.');

            return;
        }

        $this->suppliers = Supplier::query()->get();
        $this->items = Item::query()->with('category')->where('is_active', true)->get();

        if ($this->suppliers->isEmpty() || $this->items->count() < 4) {
            $this->command?->warn('Run SupplierSeeder and CatalogSeeder first.');

            return;
        }

        $this->inspectors = Inspector::query()->where('is_active', true)->get();
        $this->categoryIds = ItemCategory::query()->pluck('id', 'name');
        $this->unitIds = Unit::query()->pluck('id', 'name');
        $this->reviewer = User::query()->where('employee_no', 'DUMMY-0003')->first() ?? User::query()->first();
        $this->encoder = User::query()->where('employee_no', 'DUMMY-0004')->first() ?? $this->reviewer;
        $this->procurement = User::query()->where('employee_no', 'DUMMY-0002')->first() ?? $this->reviewer;

        $n = 0;
        foreach (self::PLAN as $status => $bands) {
            foreach ($bands as $band => $count) {
                for ($i = 0; $i < $count; $i++) {
                    $this->createPurchaseOrder(++$n, PurchaseOrderStatus::from($status), $band);
                }
            }
        }

        foreach ($this->reviewer === null ? [] : self::AGED_DELIVERY_DAYS as $age) {
            $this->createPurchaseOrder(++$n, PurchaseOrderStatus::Verified, 'aged', $age);
        }

        $this->command?->info("Fake purchase orders seeded: {$n}, deliveries: {$this->deliveriesMade}, PO files: {$this->poFilesMade}");

        if ($this->combinedFailed > 0) {
            $this->command?->warn("{$this->combinedFailed} combined PDFs could not be built (is qpdf installed?). Use Rebuild on the Documents tab later.");
        }
    }

    private function createPurchaseOrder(int $n, PurchaseOrderStatus $status, string $band, ?int $age = null): void
    {
        $isSpecial = $band === 'none' && $status !== PurchaseOrderStatus::Draft;
        $isBizbox = $n % 10 === 3;
        $term = $isSpecial ? 0 : ($age !== null ? 30 : fake()->randomElement([15, 15, 15, 15, 15, 15, 7, 30, 45, 60, 90]));

        // Some open POs got an approved extension; the band is the due date AFTER it.
        $withExtension = $band !== 'none' && $age === null
            && $n % 4 === 0
            && $this->reviewer !== null
            && in_array($status, [PurchaseOrderStatus::Uploaded, PurchaseOrderStatus::Verified], true);
        $extraDays = $withExtension ? (int) ceil($term / 2) : 0; // the sheet extends by half the term

        $poDate = null;
        $emailed = null;
        $target = $this->targetDue($band);

        // A short term with a due date far ahead would put the emailed date (and the PO date and number) in the future.
        if ($target !== null && $target->gt(Carbon::today())) {
            $term = max($term, (int) ceil(Carbon::today()->diffInDays($target)));
            $extraDays = $withExtension ? (int) ceil($term / 2) : 0;
        }

        if ($age !== null) {
            // Emailed ten days before the delivery it will get.
            $emailed = $this->paymentDay()->subDays($age + 10);
            $poDate = $emailed->copy();
        } elseif ($target !== null) {
            $emailed = $this->emailedFor($target, $term, $extraDays);
            $poDate = $emailed->copy()->subDays(fake()->numberBetween(0, 5));
        } elseif (! $isSpecial) {
            $poDate = Carbon::today()->subDays(fake()->numberBetween(1, 10)); // draft, not emailed yet
        }

        $baseDue = DueDate::fromTerm($emailed, $term);
        $due = ($baseDue !== null && $extraDays > 0) ? DueDate::extend($baseDue, $extraDays) : $baseDue;

        $poNumber = $isSpecial
            ? array_shift($this->specialNumbers)
            : $poDate->format('y-m').'-'.sprintf('%04d', 900 + $n);

        $year = ($poDate ?? Carbon::today())->format('y');

        $po = PurchaseOrder::factory()->create([
            'po_number' => $poNumber,
            'supplier_id' => $this->suppliers->random()->id,
            'po_date' => $poDate,
            'emailed_date' => $emailed,
            'delivery_term_days' => $term,
            'due_date' => $due,
            // Print fields (step 4.5), shaped like the scans: P.R. 26-03-0112, CAF 2026-0860.
            'pr_no' => $isSpecial ? null : sprintf('%s-%02d-%04d', $year, fake()->numberBetween(1, 12), fake()->numberBetween(1, 999)),
            'caf_no' => $isSpecial ? null : sprintf('%d-%04d', Carbon::today()->year, fake()->numberBetween(1, 999)),
            'mode_of_procurement' => $isSpecial ? null : fake()->randomElement((array) config('mms.print.procurement_modes')),
            'remarks' => fake()->randomElement(['for Pharmacy use', 'Baked Goods', null, null]),
            'source' => $isBizbox ? PurchaseOrderSource::BizBox : PurchaseOrderSource::Manual,
            'external_id' => $isBizbox ? sprintf('BB-%d-%05d', Carbon::today()->year, 10000 + $n) : null,
            'status' => $status,
            // Nothing is delivered yet, so a cancelled or terminated PO has nothing to pay and is closed.
            'closed_at' => in_array($status, [PurchaseOrderStatus::Cancelled, PurchaseOrderStatus::Terminated], true)
                ? now()->subDays(fake()->numberBetween(0, 10))
                : null,
        ]);

        $this->createLines($po, $isBizbox);

        // Schedule Term: one to three scheduled dates inside the original term, on every other PO.
        if ($emailed !== null && $term > 0 && $n % 2 === 0) {
            $dates = min([1, 2, 3][$n % 3], $term);

            for ($j = 1; $j <= $dates; $j++) {
                $po->schedules()->create([
                    'scheduled_date' => $emailed->copy()->addDays((int) round($term * $j / $dates)),
                ]);
            }
        }

        if ($n % 4 === 0) {
            $this->createSplit($po);
        }

        // Step 4.8: Procurement's side first (documents, history, checklist), then the later steps add their own files.
        $this->createProcurementDocuments($po, $status, $poDate, $n, $band);
        $this->createHistory($po, $status, $poDate, $n);
        $this->createChecklist($po, $status, $poDate, $n);

        $this->createTermination($po, $status, $due);
        if ($age === null) {
            $this->createDeliveries($po, $status, $poDate, $n);
        } else {
            $lines = $po->items()->orderBy('id')->get();
            $this->makeDelivery($po, $this->paymentDay()->subDays($age), DeliveryStatus::Complete, $this->shares($lines, 'full'), ['dr', 'iar', 'or']);
        }
        $this->buildCombinedPdf($po);

        if ($withExtension) {
            $po->extensions()->create([
                'extra_days' => $extraDays,
                'reason' => fake()->randomElement(self::EXTENSION_REASONS),
                'recorded_by' => $this->reviewer->id,
                'approved_by' => $this->reviewer->id,
                'approved_at' => $baseDue->copy()->subDay()->setTime(10, 0)->min(now()),
                'old_due_date' => $baseDue,
                'new_due_date' => $due,
            ]);
        }
    }

    /**
     * Step 8.1a: the termination request behind a PO seeded in a termination status (see the class comment).
     * Written directly because this is seed data; real requests go through TerminationRequestService.
     */
    private function createTermination(PurchaseOrder $po, PurchaseOrderStatus $status, ?CarbonInterface $due): void
    {
        $stage = match ($status) {
            PurchaseOrderStatus::ForTerminationApproval => 'for_approval',
            PurchaseOrderStatus::ForTermination => 'approved',
            PurchaseOrderStatus::Cancelled, PurchaseOrderStatus::Terminated => 'finalized',
            default => null,
        };

        if ($stage === null || $this->reviewer === null) {
            return;
        }

        // Received 2 to 6 days after the due date, but never later than 6 days ago, so every next step stays in the past.
        $latest = Carbon::today()->subDays(6);
        $requested = $due !== null ? $due->copy()->addDays(fake()->numberBetween(2, 6))->min($latest) : $latest->copy()->subDays(4);
        $at = fn (int $days, int $hour) => $requested->copy()->addDays($days)->setTime($hour, fake()->numberBetween(0, 59));
        $outcome = $status === PurchaseOrderStatus::Cancelled ? 'cancelled' : 'terminated';
        $authority = fake()->randomElement(['hope', 'mms_head', 'mcc']);
        $id = $this->reviewer->id;

        $attributes = [
            'purchase_order_id' => $po->id,
            'origin' => 'manual',
            'proposed_kind' => fake()->randomElement([null, 'terminated', $outcome]),
            'requester_name' => fake()->name(),
            'requester_office' => fake()->randomElement(self::TERMINATION_OFFICES),
            'requested_on' => $requested->toDateString(),
            'reason' => fake()->randomElement(self::TERMINATION_REASONS),
            'support_note' => fake()->randomElement(['Monitoring report attached to the memo.', 'Delivery monitoring sheet of the end-user.', null]),
            'recorded_by' => $id,
            'verified_at' => $at(1, 9),
            'verified_by' => $id,
            'verification_note' => fake()->randomElement(['Report checked against the delivery records.', null]),
            'sent_for_approval_at' => $at(2, 10),
            'sent_for_approval_by' => $id,
            'rule_provisional' => true,
            'created_at' => $requested->copy()->setTime(8, 30),
            'updated_at' => $at(2, 10),
        ];

        if ($stage !== 'for_approval') {
            $attributes += [
                'decision' => 'approved',
                'authority' => $authority,
                'decided_on' => $requested->copy()->addDays(4)->toDateString(),
                'decision_reference' => sprintf('Memo %d-%03d', Carbon::today()->year, fake()->numberBetween(1, 400)),
                'decided_at' => $at(4, 14),
                'decided_by' => $id,
                'updated_at' => $at(4, 14),
            ];
        }

        if ($stage === 'finalized') {
            $attributes += [
                'legal_requested_at' => $at(5, 9),
                'legal_requested_by' => $id,
                'notice_received_on' => $requested->copy()->addDays(6)->min(Carbon::today())->toDateString(),
                'outcome' => $outcome,
                'finalized_at' => $at(6, 15)->min(now()),
                'finalized_by' => $id,
            ];
            $attributes['updated_at'] = $attributes['finalized_at'];
        }

        TerminationRequest::query()->forceCreate($attributes);
    }

    /**
     * Splits every line's quantity over the term column and the date columns (step 3.3c).
     * Skipped when the PO has no dates or fewer units than dates (a date must deliver at least one unit).
     * Written directly because this is seed data; real saves go through ScheduleSplit.
     */
    private function createSplit(PurchaseOrder $po): void
    {
        $lines = $po->items()->orderBy('id')->get()->values();
        $schedules = $po->schedules()->get()->values(); // oldest date first
        $dates = $schedules->count();

        if ($dates === 0 || $lines->sum('quantity_ordered') < $dates) {
            return;
        }

        $remaining = $lines->map(fn ($line) => (int) $line->quantity_ordered)->all();
        $cells = array_fill(0, $lines->count(), array_fill(0, $dates, 0));

        // Every date takes one unit from the first line that still has units left.
        for ($j = 0; $j < $dates; $j++) {
            foreach ($remaining as $i => $left) {
                if ($left > 0) {
                    $cells[$i][$j]++;
                    $remaining[$i]--;

                    break;
                }
            }
        }

        // The rest of each line: half within the delivery term, the other half over the dates.
        foreach ($lines as $i => $line) {
            $term = intdiv($remaining[$i], 2);
            $rest = $remaining[$i] - $term;
            $each = intdiv($rest, $dates);

            for ($j = 0; $j < $dates; $j++) {
                $cells[$i][$j] += $each;
            }

            $cells[$i][0] += $rest - $each * $dates;

            $line->update(['term_quantity' => $term]);

            foreach ($schedules as $j => $schedule) {
                PoScheduleItem::query()->create([
                    'po_schedule_id' => $schedule->id,
                    'po_item_id' => $line->id,
                    'quantity' => $cells[$i][$j],
                ]);
            }
        }
    }

    /** One to four real catalog items; a BizBox PO also gets one line that is not in the catalog. */
    private function createLines(PurchaseOrder $po, bool $isBizbox): void
    {
        foreach ($this->items->random(fake()->numberBetween(1, 4)) as $item) {
            $equipment = $item->category->is_equipment;

            $po->items()->create([
                'item_id' => $item->id,
                'description' => $item->name,
                'category_id' => $item->category_id,
                'unit_id' => $item->unit_id,
                'unit_price' => $equipment ? fake()->numberBetween(5, 400) * 1000 : fake()->randomFloat(2, 15, 2500),
                'quantity_ordered' => $equipment ? fake()->numberBetween(1, 5) : fake()->numberBetween(10, 500),
                'stock_no' => $item->stock_no,
                ...$this->printedDetails($item),
            ]);
        }

        if ($isBizbox) {
            $description = array_rand(self::BIZBOX_LINES);
            [$categoryName, $unitName, $price] = self::BIZBOX_LINES[$description];

            $po->items()->create([
                'item_id' => null,
                'description' => $description,
                'category_id' => $this->categoryIds->get($categoryName) ?? $this->categoryIds->first(),
                'unit_id' => $this->unitIds->get($unitName) ?? $this->unitIds->first(),
                'unit_price' => $price,
                'quantity_ordered' => fake()->numberBetween(1, 200),
            ]);
        }
    }

    /**
     * Brand, manufacturer and country for medical lines; a short specification for the others.
     *
     * @return array<string, string|null>
     */
    private function printedDetails(Item $item): array
    {
        if (in_array($item->category->name, self::MEDICAL_CATEGORIES, true)) {
            return [
                'brand' => fake()->company(),
                'manufacturer' => fake()->company(),
                'country_of_origin' => fake()->randomElement(['Philippines', 'India', 'China', 'Germany', 'Japan']),
            ];
        }

        return ['specifications' => fake()->randomElement([null, 'Standard quality, new and unused'])];
    }

    // ---- step 4.8: what Procurement did -----------------------------------------------------------

    /** Dummy PO Bundle (and sometimes more files) uploaded by Procurement; see the class comment. */
    private function createProcurementDocuments(PurchaseOrder $po, PurchaseOrderStatus $status, ?Carbon $poDate, int $n, string $band): void
    {
        if ($this->procurement === null || ($status === PurchaseOrderStatus::Draft && $band === 'none')) {
            return;
        }

        $at = $this->submittedAt($poDate)->setTime(8, fake()->numberBetween(0, 59));
        $slug = Str::slug($po->po_number) ?: 'po';

        // A wrong file that was voided with a reason (only possible once submitted), then the right one.
        $voidedFirst = ($status === PurchaseOrderStatus::Escalated && $n % 2 === 0)
            || ($status === PurchaseOrderStatus::Uploaded && $n % 4 === 0);

        if ($voidedFirst) {
            $this->makePoFile($po, 'po_bundle', "{$slug}-wrong-file.pdf", 1, $at, 'Wrong file, the signed PO was not in it.');
            $at = $at->copy()->addMinutes(3);
        }

        $this->makePoFile($po, 'po_bundle', "{$slug}-PO-Bundle.pdf", fake()->numberBetween(2, 4), $at->copy()->addMinutes(2));

        if ($n % 3 === 0) {
            $this->makePoFile($po, 'supplier_document_checklist', "{$slug}-supplier-checklist.pdf", 2, $at->copy()->addMinutes(2));
        }

        if ($n % 5 === 0) {
            $this->makePoFile($po, 'supporting_document', "{$slug}-supplier-letter.pdf", 1, $at->copy()->addMinutes(2));
        }
    }

    /** One dummy PO file (several pages) on the private disk and its po_documents row. A voided one carries its reason. */
    private function makePoFile(PurchaseOrder $po, string $type, string $name, int $pages, CarbonInterface $at, ?string $voidReason = null): void
    {
        $at = $at->min(now()); // early in the day, a fixed office hour would be in the future

        $label = strtoupper(str_replace('_', ' ', $type));
        $path = 'po-documents/'.$po->id.'/'.Str::uuid().'.pdf';
        $pdf = $this->tinyPdf("DEMO {$label} - PO {$po->po_number}", $pages);

        Storage::disk('local')->put($path, $pdf);

        $this->documentOrder[$po->id] = ($this->documentOrder[$po->id] ?? 0) + 1;

        $document = new PoDocument;
        $document->forceFill([
            'purchase_order_id' => $po->id,
            'delivery_id' => null,
            'type' => $type,
            'original_name' => $name,
            'stored_path' => $path,
            'original_path' => null,
            'mime' => 'application/pdf',
            'size_bytes' => strlen($pdf),
            'uploaded_by' => $this->procurement->id,
            'sort_order' => $this->documentOrder[$po->id],
            'page_count' => $pages,
            'status' => $voidReason === null ? 'active' : 'void',
            'void_reason' => $voidReason,
            'voided_by' => $voidReason === null ? null : $this->procurement->id,
            'voided_at' => $voidReason === null ? null : $at->copy()->addMinutes(1),
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        $this->poFilesMade++;
    }

    /** When Procurement submitted the PO: the PO date, but never in the future. */
    private function submittedAt(?Carbon $poDate): Carbon
    {
        $at = ($poDate ?? Carbon::today()->subDays(3))->copy();

        return $at->gt(Carbon::today()) ? Carbon::today()->copy() : $at;
    }

    /**
     * The History of the PO: submitted (and verified) entries dated back to the PO date; a returned PO also gets the Reviewer's
     * reason and what needs correcting, dated now. Written with Audit::log because this is seed data (no real status change).
     */
    private function createHistory(PurchaseOrder $po, PurchaseOrderStatus $status, ?Carbon $poDate, int $n): void
    {
        if ($this->procurement === null || $this->reviewer === null || $status === PurchaseOrderStatus::Draft) {
            return;
        }

        $submitted = $this->submittedAt($poDate)->setTime(9, 5);
        $documents = PoDocument::query()->where('purchase_order_id', $po->id)->where('status', 'active')->count();

        $this->logStatus($po, 'Draft', 'Uploaded', $this->procurement, $submitted, null, $documents > 0 ? ['documents' => $documents] : []);

        if ($status === PurchaseOrderStatus::Escalated) {
            [$reason, $needs] = self::RETURN_REASONS[$this->returnsSeen++ % count(self::RETURN_REASONS)];

            $this->logStatus($po, 'Uploaded', 'Returned to Procurement', $this->reviewer, now()->subMinutes(5 + $this->returnsSeen), $reason, $needs === [] ? [] : ['needs' => $needs]);

            return;
        }

        if ($status !== PurchaseOrderStatus::Uploaded) {
            $this->logStatus($po, 'Uploaded', 'Verified', $this->reviewer, $submitted->copy()->addDay()->min(now())->setTime(14, 20));
        }
    }

    /** @param  array<string, mixed>  $extra */
    private function logStatus(PurchaseOrder $po, string $from, string $to, User $causer, CarbonInterface $when, ?string $reason = null, array $extra = []): void
    {
        $when = $when->min(now());

        $activity = Audit::log(
            event: 'status_changed',
            subject: $po,
            description: "Status changed: {$po->po_number} ({$from} to {$to})",
            old: ['status' => $from],
            new: ['status' => $to],
            reason: $reason,
            extra: $extra,
            causer: $causer,
            log: 'po',
        );

        $activity?->forceFill(['created_at' => $when, 'updated_at' => $when])->save();
    }

    /**
     * The supplier papers checklist (step 4.8b) as Procurement marked it; see the class comment for the variations.
     * Written directly because this is seed data; real saves go through PoChecklistService.
     */
    private function createChecklist(PurchaseOrder $po, PurchaseOrderStatus $status, ?Carbon $poDate, int $n): void
    {
        $marks = in_array($status, [
            PurchaseOrderStatus::Draft, PurchaseOrderStatus::Uploaded, PurchaseOrderStatus::Escalated, PurchaseOrderStatus::Verified,
            PurchaseOrderStatus::ForTerminationApproval, PurchaseOrderStatus::ForTermination,
        ], true);

        if (! $marks || $this->procurement === null || $this->reviewer === null) {
            return;
        }

        if ($status === PurchaseOrderStatus::Draft && ($po->documents()->doesntExist() || $n % 2 !== 0)) {
            return;
        }

        $items = PoChecklistForm::resolve($po->fresh())['items'];
        $incomplete = $status === PurchaseOrderStatus::Draft || $n % 5 === 0;
        $count = $incomplete ? (int) ceil(count($items) * 0.6) : count($items);
        $at = $this->submittedAt($poDate)->setTime(8, 45);
        $rows = [];

        foreach (array_slice($items, 0, $count) as $item) {
            $row = new PoChecklistItem;
            $row->forceFill([
                'purchase_order_id' => $po->id,
                'item_key' => $item['key'],
                'label' => mb_substr($item['label'], 0, 200),
                'state' => $item['required'] ? 'ok' : 'na',
                'set_by' => $this->procurement->id,
                'set_at' => $at,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $rows[] = $row;
        }

        $required = array_values(array_filter($rows, fn (PoChecklistItem $row) => $row->state === 'ok'));

        // The Reviewer found a required paper missing in the bundle (a returned PO, or some uploaded ones).
        if ($required !== [] && ($status === PurchaseOrderStatus::Escalated || ($status === PurchaseOrderStatus::Uploaded && $n % 4 === 0))) {
            $required[0]->forceFill([
                'review_state' => 'missing',
                'review_note' => 'Not found in the PO Bundle',
                'reviewed_by' => $this->reviewer->id,
                'reviewed_at' => $at->copy()->addHour()->min(now()),
            ]);
        }

        if ($status === PurchaseOrderStatus::Verified) {
            // A paper Procurement said would come with the delivery.
            if ($n % 6 === 0 && count($required) > 1) {
                $required[1]->forceFill(['state' => 'missing', 'note' => 'The supplier will bring it with the delivery']);
            }

            // A paper updated after verification: the Reviewer's mark was replaced, and the reason is kept.
            if ($n % 9 === 0 && $required !== []) {
                $required[0]->forceFill([
                    'reviewed_by' => $this->reviewer->id,
                    'reviewed_at' => $at->copy()->addHour()->min(now()),
                    'last_reason' => 'The supplier sent it after the PO was verified.',
                    'set_at' => $at->copy()->addDays(2)->min(now()),
                ]);
            }
        }

        foreach ($rows as $row) {
            $row->save();
        }
    }

    /** Builds the combined PDF the normal way (needs qpdf). A failure is counted and the PO shows "not built yet". */
    private function buildCombinedPdf(PurchaseOrder $po): void
    {
        if (! PoDocument::query()->where('purchase_order_id', $po->id)->where('status', 'active')->exists()) {
            return;
        }

        try {
            app(PoConsolidatedPdfService::class)->rebuild($po->fresh());

            if ($po->fresh()->consolidated_stale) {
                $this->combinedFailed++;
            }
        } catch (\Throwable) {
            $this->combinedFailed++;
        }
    }

    // ---- step 8.2a: deliveries -----------------------------------------------------------------

    /** Picks the scenario of this PO (see the class comment) and builds it. */
    private function createDeliveries(PurchaseOrder $po, PurchaseOrderStatus $status, ?Carbon $poDate, int $n): void
    {
        if ($this->reviewer === null) {
            return;
        }

        $scenario = match ($status) {
            PurchaseOrderStatus::Verified => self::DELIVERY_SCENARIOS[$this->verifiedSeen++ % count(self::DELIVERY_SCENARIOS)],
            PurchaseOrderStatus::ForTerminationApproval => 'partial',
            PurchaseOrderStatus::ForTermination => 'partial_replacement',
            default => 'none',
        };

        $lines = $po->items()->orderBy('id')->get();

        if ($scenario === 'none' || $lines->isEmpty()) {
            return;
        }

        $today = Carbon::today();
        $start = ($poDate ?? $today->copy()->subDays(14))->copy()->startOfDay();
        $start = $start->gt($today) ? $today->copy() : $start;
        // Only AGED_DELIVERY_DAYS may reach the 45-day payment warning.
        $start = $start->max($today->copy()->subDays(40));
        $firstDate = $this->dateBetween($start, $today->copy()->min($start->copy()->addDays(10)));
        $secondDate = $this->dateBetween($firstDate, $today);

        switch ($scenario) {
            case 'uploading':
                $this->makeDelivery($po, $firstDate, DeliveryStatus::ForUploading, [], ['dr']);

                break;

            case 'awaiting_items':
                $this->makeDelivery($po, $firstDate, DeliveryStatus::Complete, [], ['dr', 'iar', 'or']);

                break;

            case 'partial':
            case 'partial_replacement':
                $rows = $this->makeDelivery($po, $firstDate, DeliveryStatus::Complete, $this->shares($lines, 'partial'), ['dr', 'iar', 'or']);

                if ($scenario === 'partial_replacement') {
                    $this->createReplacement($po, $rows, $firstDate, $n);
                }

                break;

            case 'full_one':
                // The whole order in ONE delivery: fully delivered (nothing is paid, so the PO stays open).
                $this->makeDelivery($po, $firstDate, DeliveryStatus::Complete, $this->shares($lines, 'full'), ['dr', 'iar', 'or']);

                break;

            case 'partial_two':
                // Two partial deliveries (a third of every line each): delivered but not complete.
                $this->makeDelivery($po, $firstDate, DeliveryStatus::Complete, $this->shares($lines, 'third'), ['dr', 'iar', 'or']);
                $more = $this->shares($lines, 'third');

                if ($more !== []) {
                    $this->makeDelivery($po, $secondDate, DeliveryStatus::Complete, $more, ['dr', 'iar', 'or']);
                }

                break;

            case 'full_two':
                $this->makeDelivery($po, $firstDate, DeliveryStatus::Complete, $this->shares($lines, 'first_half'), ['dr', 'iar', 'or']);
                $rest = $this->shares($lines, 'second_half');

                if ($rest !== []) {
                    $this->makeDelivery($po, $secondDate, DeliveryStatus::Complete, $rest, ['dr', 'iar', 'or']);
                }

                break;

            case 'partial_voided':
                // A delivery entered by mistake (voided with its quantities), then the real one.
                $this->makeDelivery($po, $firstDate, DeliveryStatus::Voided, $this->shares($lines, 'partial'), []);
                $this->makeDelivery($po, $secondDate, DeliveryStatus::Complete, $this->shares($lines, 'partial'), ['dr', 'iar', 'or']);

                break;
        }
    }

    /**
     * How much of each line a delivery brings, as whole units: line id => quantity. A line with nothing to bring is left out.
     * "partial" never completes a line, so the PO is never fully delivered by it; "first_half" and "second_half" add up to the order.
     *
     * @return array<int, int>
     */
    private function shares(Collection $lines, string $kind): array
    {
        $shares = [];

        foreach ($lines as $line) {
            $ordered = (int) $line->quantity_ordered;

            $quantity = match ($kind) {
                'first_half' => (int) ceil($ordered / 2),
                'second_half' => $ordered - (int) ceil($ordered / 2),
                'full' => $ordered,
                'third' => (int) floor($ordered / 3),
                default => min(max(1, (int) floor($ordered * fake()->randomFloat(2, 0.3, 0.6))), $ordered - 1),
            };

            if ($quantity > 0) {
                $shares[$line->id] = $quantity;
            }
        }

        return $shares;
    }

    /**
     * One delivery (one IAR): the row, its IAR number from the counter, the people, the quantity rows and the dummy files.
     *
     * @param  array<int, int>  $shares  line id => quantity
     * @param  list<string>  $documents  document type keys to attach (dr, iar, or)
     * @return list<DeliveryItem> the quantity rows made
     */
    private function makeDelivery(PurchaseOrder $po, Carbon $date, DeliveryStatus $status, array $shares, array $documents): array
    {
        $voided = $status === DeliveryStatus::Voided;
        $encoder = $this->encoder ?? $this->reviewer;
        $lines = $po->items()->get()->keyBy('id');
        $number = $this->nextIarNumber($date->year);

        $cents = 0;

        foreach ($shares as $lineId => $quantity) {
            $cents += (int) round($quantity * (float) $lines[$lineId]->unit_price * 100);
        }

        if ($cents === 0) {
            // No quantities yet: the amount is just what the invoice says (about a third of the PO).
            $total = $lines->sum(fn ($line) => (float) $line->unit_price * (int) $line->quantity_ordered);
            $cents = max(100, (int) round($total * 100 / 3));
        }

        $at = $date->copy()->setTime(9, fake()->numberBetween(0, 59))->min(now()); // never "hours from now"

        $delivery = new Delivery;
        $delivery->forceFill([
            'purchase_order_id' => $po->id,
            'status' => $status,
            'invoice_no' => 'INV-'.fake()->numerify('######'),
            'iar_series' => IarSeriesType::Regular,
            'iar_number' => $number,
            'fund_cluster' => '01',
            'amount_cents' => $cents,
            'date_received' => $date->toDateString(),
            'void_reason' => $voided ? 'Entered by mistake: wrong PO.' : null,
            'voided_by' => $voided ? $this->reviewer->id : null,
            'voided_at' => $voided ? $at->copy()->addHour() : null,
            'created_by' => $encoder->id,
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        $this->reserveIarNumber($number, $delivery, $at, $voided);

        $sort = 0;

        foreach ($this->pickInspectors() as [$name, $position]) {
            $delivery->signatories()->save(new DeliverySignatory([
                'role' => DeliverySignatoryRole::Inspector,
                'name' => $name,
                'position' => $position,
                'sort_order' => $sort++,
            ]));
        }

        $delivery->signatories()->save(new DeliverySignatory([
            'role' => DeliverySignatoryRole::EndUser,
            'name' => fake()->name(),
            'position' => fake()->randomElement(self::INSPECTOR_POSITIONS),
            'sort_order' => $sort,
        ]));

        $rows = [];

        foreach ($shares as $lineId => $quantity) {
            $row = new DeliveryItem;
            $row->forceFill([
                'delivery_id' => $delivery->id,
                'po_item_id' => $lineId,
                'quantity' => number_format($quantity, 3, '.', ''),
                'delivered_on' => $date->toDateString(),
                'status' => $voided ? DeliveryItemStatus::Voided : DeliveryItemStatus::Active,
                'over_delivery' => false,
                'void_reason' => $voided ? $delivery->void_reason : null,
                'voided_by' => $voided ? $this->reviewer->id : null,
                'voided_at' => $voided ? $delivery->voided_at : null,
                'recorded_by' => $this->reviewer->id,
                'created_at' => $at,
                'updated_at' => $at,
            ])->save();

            $rows[] = $row;
        }

        foreach ($documents as $type) {
            $this->makeDocument($po, $delivery, $type, $at);
        }

        $this->deliveriesMade++;

        return $voided ? [] : $rows;
    }

    /**
     * One or two inspectors from the imported list, or made-up ones when the list is empty.
     *
     * @return list<array{string, string}> [name, position]
     */
    private function pickInspectors(): array
    {
        $count = fake()->numberBetween(1, 2);

        if ($this->inspectors->isEmpty()) {
            return array_map(fn () => [fake()->name(), fake()->randomElement(self::INSPECTOR_POSITIONS)], range(1, $count));
        }

        return $this->inspectors->random(min($count, $this->inspectors->count()))
            ->map(fn (Inspector $inspector) => [(string) $inspector->name, (string) $inspector->position])
            ->values()->all();
    }

    /** "Today" as the payment monitoring counts it (the office's time zone, not UTC). */
    private function paymentDay(): Carbon
    {
        return Carbon::parse(PoTiming::today()->toDateString());
    }

    /** The next regular IAR number of the year, taken from the real counter (the series is created when the year has none). */
    private function nextIarNumber(int $year): string
    {
        $series = IarSeries::query()->where('type', IarSeriesType::Regular->value)->where('year', $year)->first();

        if ($series === null) {
            $series = new IarSeries;
            $series->forceFill(['type' => IarSeriesType::Regular, 'year' => $year, 'next_number' => 1])->save();
        }

        $sequence = max(1, (int) $series->next_number);
        $series->forceFill(['next_number' => $sequence + 1])->save();

        return IarSeriesType::Regular->format($year, $sequence);
    }

    /** Records the number in iar_numbers (a voided delivery voids its number too, so it is never used again). */
    private function reserveIarNumber(string $number, Delivery $delivery, Carbon $at, bool $voided): void
    {
        $series = IarSeries::query()->where('type', IarSeriesType::Regular->value)->where('year', $delivery->date_received->year)->firstOrFail();

        $row = new IarNumber;
        $row->forceFill([
            'number' => $number,
            'iar_series_id' => $series->id,
            'sequence' => (int) substr($number, strrpos($number, '-') + 1),
            'status' => $voided ? IarNumberStatus::Void : IarNumberStatus::Used,
            'delivery_id' => $delivery->id,
            'void_reason' => $voided ? $delivery->void_reason : null,
            'reserved_by' => $delivery->created_by,
            'reserved_at' => $at,
            'voided_by' => $voided ? $this->reviewer->id : null,
            'voided_at' => $voided ? $delivery->voided_at : null,
        ])->save();
    }

    /** One small dummy PDF on the private disk and its po_documents row (page_count 1). */
    private function makeDocument(PurchaseOrder $po, Delivery $delivery, string $type, Carbon $at): void
    {
        $label = strtoupper($type);
        $path = 'po-documents/'.$po->id.'/'.Str::uuid().'.pdf';
        $pdf = $this->tinyPdf("DEMO {$label} - PO {$po->po_number} - IAR {$delivery->iar_number}");

        Storage::disk('local')->put($path, $pdf);

        $this->documentOrder[$po->id] = ($this->documentOrder[$po->id] ?? 0) + 1;

        $document = new PoDocument;
        $document->forceFill([
            'purchase_order_id' => $po->id,
            'delivery_id' => $delivery->id,
            'type' => $type,
            'original_name' => "{$label}-{$delivery->iar_number}.pdf",
            'stored_path' => $path,
            'original_path' => null,
            'mime' => 'application/pdf',
            'size_bytes' => strlen($pdf),
            'uploaded_by' => $delivery->created_by,
            'sort_order' => $this->documentOrder[$po->id],
            'page_count' => 1,
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();
    }

    /**
     * Step 8.2a and 8.2b (Flow B): a replacement request on a delivered row, to see the Replacements tab at work. The requests take
     * these stages in turn: waiting for the notice, notice requested, notice with its letter, Pull-Out Form completed, retrieved by
     * the supplier, and received (its item replaced). Dates are kept in order and never in the future. Written directly because this
     * is seed data; real changes go through ReplacementRequestService.
     *
     * @param  list<DeliveryItem>  $rows
     */
    private function createReplacement(PurchaseOrder $po, array $rows, Carbon $deliveredOn, int $n): void
    {
        if ($rows === [] || $this->reviewer === null) {
            return;
        }

        $variant = $this->replacementSeen++ % 6;
        $row = $rows[0];
        $contacted = $deliveredOn->copy()->addDay()->min(Carbon::today());
        $at = $contacted->copy()->setTime(10, fake()->numberBetween(0, 59));
        $noticeAt = $variant >= 1 ? $at->copy()->addDay()->min(now()) : null;
        $pullOutAt = $variant >= 3 ? $noticeAt->copy()->min(now()) : null;
        $retrievedOn = $variant >= 4 ? $pullOutAt->copy()->addDay()->min(Carbon::today()) : null;
        $receivedOn = $variant >= 5 ? $retrievedOn->copy()->addDay()->min(Carbon::today()) : null;

        $request = new ReplacementRequest;
        $request->forceFill([
            'purchase_order_id' => $po->id,
            'reason' => fake()->randomElement(self::REPLACEMENT_REASONS),
            'supplier_contacted_on' => $contacted->toDateString(),
            'supplier_contact_note' => fake()->randomElement(['Called the sales office.', 'Sent an email to the supplier.', null]),
            'recorded_by' => $this->reviewer->id,
            'advance_notice_requested_at' => $noticeAt,
            'advance_notice_requested_by' => $noticeAt ? $this->reviewer->id : null,
            'pull_out_completed_at' => $pullOutAt,
            'pull_out_completed_by' => $pullOutAt ? $this->reviewer->id : null,
            'supplier_retrieved_on' => $retrievedOn?->toDateString(),
            'received_on' => $receivedOn?->toDateString(),
            'remarks' => $receivedOn ? 'Replacement checked and accepted by the end-user.' : null,
            'rule_provisional' => true,
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        $item = new ReplacementItem;
        $item->forceFill([
            'replacement_request_id' => $request->id,
            'delivery_item_id' => $row->id,
            'quantity' => number_format(min(1, (float) $row->quantity), 3, '.', ''),
            'remarks' => fake()->randomElement(['Crushed packaging', 'Wrong lot number', null]),
            'status' => $receivedOn ? 'replaced' : 'for_replacement',
            'replaced_on' => $receivedOn?->toDateString(),
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        if ($variant === 2) {
            $this->makeReplacementLetter($po, $request, $at);
        }
    }

    /** The Advance Notice Letter of a replacement request: a dummy PDF stored with replacement_request_id (never in the PO Bundle). */
    private function makeReplacementLetter(PurchaseOrder $po, ReplacementRequest $request, Carbon $at): void
    {
        $path = 'po-documents/'.$po->id.'/'.Str::uuid().'.pdf';
        $pdf = $this->tinyPdf("DEMO ADVANCE NOTICE LETTER - PO {$po->po_number}");

        Storage::disk('local')->put($path, $pdf);

        $this->documentOrder[$po->id] = ($this->documentOrder[$po->id] ?? 0) + 1;

        $document = new PoDocument;
        $document->forceFill([
            'purchase_order_id' => $po->id,
            'delivery_id' => null,
            'termination_request_id' => null,
            'replacement_request_id' => $request->id,
            'type' => 'advance_notice_letter',
            'original_name' => 'advance-notice-letter.pdf',
            'stored_path' => $path,
            'original_path' => null,
            'mime' => 'application/pdf',
            'size_bytes' => strlen($pdf),
            'uploaded_by' => $this->reviewer->id,
            'sort_order' => $this->documentOrder[$po->id],
            'page_count' => 1,
            'created_at' => $at->copy()->addDay()->min(now()),
            'updated_at' => $at->copy()->addDay()->min(now()),
        ])->save();
    }

    /** A random day from $from to $to, both included. */
    private function dateBetween(Carbon $from, Carbon $to): Carbon
    {
        $days = max(0, (int) floor($from->diffInDays($to, false)));

        return $from->copy()->addDays($days > 0 ? fake()->numberBetween(0, $days) : 0);
    }

    /** A valid A4 PDF with one line of text on each page (enough for the viewer and for qpdf). */
    private function tinyPdf(string $text, int $pages = 1): string
    {
        $text = str_replace(['\\', '(', ')'], ' ', $text);
        $pages = max(1, $pages);
        $font = 3 + 2 * $pages;

        // 1 catalog, 2 page list, then (page, content) for every page, then the font.
        $kids = [];
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];

        for ($i = 0; $i < $pages; $i++) {
            $page = 3 + 2 * $i;
            $kids[] = "{$page} 0 R";
            $stream = 'BT /F1 14 Tf 56 780 Td ('.$text.' - page '.($i + 1).' of '.$pages.') Tj ET';

            $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents ".($page + 1)." 0 R /Resources << /Font << /F1 {$font} 0 R >> >> >>";
            $objects[$page + 1] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids)."] /Count {$pages} >>";
        $objects[$font] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function targetDue(string $band): ?Carbon
    {
        $today = Carbon::today();

        return match ($band) {
            'due_in_10_45' => $today->copy()->addDays(fake()->numberBetween(10, 45)),
            'due_in_1_3' => $today->copy()->addDays(fake()->numberBetween(1, 3)),
            'due_today' => $today,
            'late_1_3' => $today->copy()->subDays(fake()->numberBetween(1, 3)),
            'late_4_7' => $today->copy()->subDays(fake()->numberBetween(4, 7)),
            'late_12_60' => $today->copy()->subDays(fake()->numberBetween(12, 60)),
            default => null,
        };
    }

    /**
     * An emailed date whose due date (after any extension) lands on the target,
     * or a day or two before it when working-day counting skips weekends.
     */
    private function emailedFor(Carbon $target, int $term, int $extraDays): Carbon
    {
        $emailed = $target->copy()->subDays($term + $extraDays);

        while ($this->finalDue($emailed, $term, $extraDays)->gt($target)) {
            $emailed->subDay();
        }

        return $emailed;
    }

    private function finalDue(Carbon $emailed, int $term, int $extraDays): Carbon
    {
        $due = DueDate::fromTerm($emailed, $term) ?? $emailed;
        $finalDue = $extraDays > 0 ? DueDate::extend($due, $extraDays) : $due;

        return Carbon::instance($finalDue ?? $due);
    }
}
