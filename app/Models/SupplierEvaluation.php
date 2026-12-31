<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Written only by SupplierEvaluationService (decision 92). */
class SupplierEvaluation extends Model
{
    protected $guarded = ['*'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'period_from' => 'date', 'period_to' => 'date', 'finalized_at' => 'datetime',
            'details' => 'array', 'suggested' => 'array', 'criteria' => 'array',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }

    /** Total of the chosen lines; null until all three are chosen. */
    public function total(): ?int
    {
        $total = 0;

        foreach ($this->criteria as $key => $criterion) {
            $points = $criterion['options'][$this->details['choices'][$key] ?? '']['points'] ?? null;

            if ($points === null) {
                return null;
            }

            $total += $points;
        }

        return $total;
    }

    public function rating(): ?string
    {
        $total = $this->total();

        foreach ($total === null ? [] : config('supplier_evaluation.ratings') as $name => $lowest) {
            if ($total >= $lowest) {
                return $name;
            }
        }

        return null;
    }

    public function auditLabel(): string
    {
        return $this->series_number ?? "Evaluation draft #{$this->id}";
    }
}
