<?php

namespace App\Services;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierEvaluation;
use App\Models\User;
use App\Support\Audit;
use App\Support\PoTiming;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Decision 92: drafts with suggested scores from the records, then a numbered, locked final copy. */
class SupplierEvaluationService
{
    /**
     * What the records show for one supplier: POs that were in force, whose due date is inside the period and already past
     * or today. Cancelled POs are left out; terminated ones count as not on time.
     *
     * @return array{quality: array<string, mixed>, timeliness: array<string, mixed>, service: array<string, mixed>}
     */
    public function suggest(int $supplierId, string $from, string $to): array
    {
        $today = PoTiming::today()->toDateString();

        $orders = PurchaseOrder::query()
            ->where('supplier_id', $supplierId)
            ->whereIn('status', [
                PurchaseOrderStatus::Verified->value, PurchaseOrderStatus::ForTerminationApproval->value,
                PurchaseOrderStatus::ForTermination->value, PurchaseOrderStatus::Terminated->value,
            ])
            ->whereDate('due_date', '>=', $from)
            ->whereDate('due_date', '<=', min($to, $today))
            ->get(['id', 'due_date']);

        // Delivered rows still in force (row active, delivery not voided).
        $rows = DB::table('delivery_items')
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->whereIn('deliveries.purchase_order_id', $orders->pluck('id'))
            ->whereNull('deliveries.voided_at')
            ->where('delivery_items.status', 'active')
            ->get(['delivery_items.id', 'delivery_items.po_item_id', 'delivery_items.quantity', 'delivery_items.delivered_on']);

        $replaced = DB::table('replacement_items')
            ->join('replacement_requests', 'replacement_requests.id', '=', 'replacement_items.replacement_request_id')
            ->whereNull('replacement_requests.withdrawn_at')
            ->whereIn('replacement_items.delivery_item_id', $rows->pluck('id'))
            ->distinct()->pluck('replacement_items.delivery_item_id')->count();

        $lines = DB::table('po_items')->whereIn('purchase_order_id', $orders->pluck('id'))->get(['id', 'purchase_order_id', 'quantity_ordered'])->groupBy('purchase_order_id');
        $byLine = $rows->groupBy('po_item_id');

        $onTime = $orders->filter(function (PurchaseOrder $po) use ($lines, $byLine) {
            $due = $po->due_date->toDateString();
            $items = $lines->get($po->id, collect());

            return $items->isNotEmpty() && $items->every(fn ($line) => (float) $byLine->get($line->id, collect())
                ->filter(fn ($row) => substr((string) $row->delivered_on, 0, 10) <= $due)
                ->sum('quantity') >= (float) $line->quantity_ordered - 0.0005);
        })->count();

        $quality = $rows->isEmpty() ? null : $this->share($rows->count() - $replaced, $rows->count());
        $timeliness = $orders->isEmpty() ? null : $this->share($onTime, $orders->count());

        return [
            'quality' => ['key' => $this->line('quality', $quality), 'percent' => $quality, 'good' => $rows->count() - $replaced, 'of' => $rows->count()],
            'timeliness' => [
                'key' => $orders->isNotEmpty() && $rows->isEmpty() ? 'e' : $this->line('timeliness', $timeliness),
                'percent' => $timeliness, 'good' => $onTime, 'of' => $orders->count(),
            ],
            'service' => ['key' => null, 'percent' => null, 'good' => null, 'of' => null],
        ];
    }

    public function create(Supplier $supplier, string $from, string $to, User $actor): SupplierEvaluation
    {
        $suggested = $this->suggest($supplier->id, $from, $to);

        $evaluation = new SupplierEvaluation;
        $evaluation->forceFill([
            'supplier_id' => $supplier->id,
            'period_from' => $from,
            'period_to' => $to,
            'created_by' => $actor->getKey(),
            'suggested' => $suggested,
            'criteria' => config('supplier_evaluation.criteria'),
            'details' => [
                'contact_person' => $supplier->contact_person,
                'address' => $supplier->address,
                'contact_no' => $supplier->contact_no,
                'evaluation_date' => PoTiming::today()->toDateString(),
                'choices' => array_map(fn (array $s) => $s['key'], $suggested),
                'remarks' => [],
                'improvement' => false,
                'blacklisting' => false,
                'evaluator_name' => $actor->name,
                'designation' => null,
                'department' => null,
            ],
        ])->save();

        return $evaluation;
    }

    /** @param array<string, mixed> $details validated header boxes, choices, remarks and evaluator */
    public function update(SupplierEvaluation $evaluation, array $details): void
    {
        $this->mustBeDraft($evaluation);

        foreach ($evaluation->criteria as $key => $criterion) {
            $chosen = $details['choices'][$key] ?? null;
            $suggested = $evaluation->suggested[$key]['key'] ?? null;

            if ($chosen !== null && ! isset($criterion['options'][$chosen])) {
                throw ValidationException::withMessages(["choices.$key" => 'Choose one of the listed lines.']);
            }

            if ($suggested !== null && $chosen !== null && $chosen !== $suggested && trim((string) ($details['remarks'][$key] ?? '')) === '') {
                throw ValidationException::withMessages(["remarks.$key" => 'Say why this differs from what the records show.']);
            }
        }

        $evaluation->forceFill(['details' => [...$evaluation->details, ...$details]])->save();
    }

    public function finalize(SupplierEvaluation $evaluation, User $actor): void
    {
        DB::transaction(function () use ($evaluation, $actor): void {
            $locked = SupplierEvaluation::query()->lockForUpdate()->findOrFail($evaluation->id);
            $this->mustBeDraft($locked);

            if ($locked->total() === null || trim((string) ($locked->details['evaluator_name'] ?? '')) === '') {
                throw ValidationException::withMessages(['finalize' => 'Choose a line for all three criteria and give the evaluator’s name, then save.']);
            }

            $prefix = 'SPES-'.PoTiming::today()->format('ym').'-';
            $last = SupplierEvaluation::query()->where('series_number', 'like', $prefix.'%')->orderByDesc('series_number')->value('series_number');
            $number = $prefix.str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 3, '0', STR_PAD_LEFT);

            $locked->forceFill(['status' => 'final', 'series_number' => $number, 'finalized_at' => now()])->save();

            Audit::log(event: 'evaluation_finalized', subject: $locked, description: "Finalized supplier evaluation {$number}", causer: $actor, log: 'evaluation');
        });

        $evaluation->refresh();
    }

    public function delete(SupplierEvaluation $evaluation): void
    {
        $this->mustBeDraft($evaluation);
        $evaluation->delete();
    }

    private function mustBeDraft(SupplierEvaluation $evaluation): void
    {
        if ($evaluation->isFinal()) {
            throw ValidationException::withMessages(['finalize' => 'A finalized evaluation cannot be changed.']);
        }
    }

    private function share(int $good, int $of): float
    {
        return floor($good / $of * 10000) / 100;
    }

    private function line(string $criterion, ?float $percent): ?string
    {
        foreach ($percent === null ? [] : config("supplier_evaluation.criteria.$criterion.options") as $key => $option) {
            if ($option['min'] !== null && $percent >= $option['min']) {
                return $key;
            }
        }

        return null;
    }
}
