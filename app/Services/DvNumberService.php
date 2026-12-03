<?php

namespace App\Services;

use App\Enums\DvNumberStatus;
use App\Models\DvNumber;
use App\Models\DvSeries;
use App\Support\Audit;
use App\Support\DisplayTime;
use App\Support\DvNumberFormat;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DV numbering (step 7.2, PHASE-7-PLAN D2, decision 64). Same pattern as IarNumberService (decision 46):
 *
 *   suggest()      the next free number of a year. Does NOT use it up.
 *   reserve()      saves a number (the suggested one or one typed by staff). DisbursementVoucherService::generate() calls it
 *                  inside the DV save. The database rejects a duplicate.
 *   void()         cancels a number with a reason. A voided number is never suggested or reserved again.
 *   setCounter()   Admin: set where a year starts counting.
 *
 * Every method that changes data runs in one transaction and locks the series row first. Audit entries go to log "dv".
 * The format (V-26-0001) is App\Support\DvNumberFormat, config dv.numbering.
 */
class DvNumberService
{
    private const MAX_SEQUENCE = 999999;

    /** @return array{year: int, sequence: int, number: string} */
    public function suggest(?int $year = null): array
    {
        $year = $this->checkedYear($year ?? $this->currentYear());

        return DB::transaction(function () use ($year): array {
            $series = $this->lockedSeries($year);
            $sequence = $series->next_number;

            // Defensive: skip anything already recorded (used or void) in this year.
            while (DvNumber::query()->where('dv_series_id', $series->id)->where('sequence', $sequence)->exists()) {
                $sequence++;
            }

            return ['year' => $year, 'sequence' => $sequence, 'number' => DvNumberFormat::format($year, $sequence)];
        });
    }

    /** @throws ValidationException (key "dv_number") when the number is malformed or already recorded */
    public function reserve(int $year, string $number, ?int $voucherId = null): DvNumber
    {
        $year = $this->checkedYear($year);
        $number = strtoupper(trim($number));
        $sequence = DvNumberFormat::parse($year, $number);

        if ($sequence === null) {
            throw ValidationException::withMessages(['dv_number' => 'Write the DV number like '.DvNumberFormat::format($year, 1)." for {$year}."]);
        }

        return DB::transaction(function () use ($year, $number, $sequence, $voucherId): DvNumber {
            $series = $this->lockedSeries($year);

            if ($existing = DvNumber::query()->where('number', $number)->first()) {
                throw $this->duplicate($existing);
            }

            $row = new DvNumber;
            $row->forceFill([
                'number' => $number,
                'dv_series_id' => $series->id,
                'sequence' => $sequence,
                'status' => DvNumberStatus::Used,
                'disbursement_voucher_id' => $voucherId,
                'reserved_by' => Auth::id(),
                'reserved_at' => now(),
            ]);

            try {
                $row->save();
            } catch (UniqueConstraintViolationException) {
                throw $this->duplicate(DvNumber::query()->where('number', $number)->first());
            }

            // A number typed above the counter pushes the counter past it.
            if ($sequence >= $series->next_number) {
                $series->forceFill(['next_number' => $sequence + 1])->save();
            }

            Audit::log(
                event: 'dv_number_reserved',
                subject: $row,
                description: 'DV number reserved: '.$number,
                new: ['dv_number' => $number, 'series' => $series->auditLabel()],
                log: 'dv',
            );

            return $row;
        });
    }

    /** @throws ValidationException (key "reason" or "dv_number") */
    public function void(DvNumber $number, string $reason): DvNumber
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of 5 to 500 characters.']);
        }

        return DB::transaction(function () use ($number, $reason): DvNumber {
            $row = DvNumber::query()->whereKey($number->getKey())->lockForUpdate()->firstOrFail();

            if ($row->status === DvNumberStatus::Void) {
                throw ValidationException::withMessages(['dv_number' => "DV number {$row->number} is already voided."]);
            }

            $row->forceFill(['status' => DvNumberStatus::Void, 'void_reason' => $reason, 'voided_by' => Auth::id(), 'voided_at' => now()])->save();

            Audit::log(
                event: 'dv_number_voided',
                subject: $row,
                description: 'DV number voided: '.$row->number,
                old: ['status' => DvNumberStatus::Used->label()],
                new: ['status' => DvNumberStatus::Void->label()],
                reason: $reason,
                log: 'dv',
            );

            return $row;
        });
    }

    /**
     * Admin: set the number a year starts from. It must be above the highest number already recorded (used or void).
     *
     * @return bool true if the counter changed
     *
     * @throws ValidationException (key "next_number")
     */
    public function setCounter(int $year, int $next): bool
    {
        $year = $this->checkedYear($year);

        if ($next < 1 || $next > self::MAX_SEQUENCE) {
            throw ValidationException::withMessages(['next_number' => 'The counter must be a whole number from 1 to '.self::MAX_SEQUENCE.'.']);
        }

        return DB::transaction(function () use ($year, $next): bool {
            $series = $this->lockedSeries($year);
            $highest = (int) DvNumber::query()->where('dv_series_id', $series->id)->max('sequence');

            if ($next <= $highest) {
                throw ValidationException::withMessages(['next_number' => "The counter must be above {$highest}, the highest number already recorded for {$year}."]);
            }

            if ($next === $series->next_number) {
                return false;
            }

            $old = $series->next_number;
            $series->forceFill(['next_number' => $next])->save();

            Audit::log(
                event: 'dv_counter_set',
                subject: $series,
                description: 'DV counter set: '.$year.' now starts at '.DvNumberFormat::format($year, $next),
                old: ['next_number' => $old],
                new: ['next_number' => $next],
                log: 'dv',
            );

            return true;
        });
    }

    /**
     * One row per year that exists, plus the current year if it does not exist yet (shown as "Not started", next number 1).
     *
     * @return list<array<string, mixed>>
     */
    public function seriesOverview(): array
    {
        $rows = DvSeries::query()
            ->withCount([
                'numbers as used_count' => fn ($q) => $q->where('status', DvNumberStatus::Used->value),
                'numbers as void_count' => fn ($q) => $q->where('status', DvNumberStatus::Void->value),
            ])
            ->withMax('numbers', 'sequence')
            ->orderByDesc('year')
            ->get();

        $list = $rows->map(fn (DvSeries $s) => $this->seriesRow($s->year, $s->next_number, $s->numbers_max_sequence, (int) $s->used_count, (int) $s->void_count, true))->all();

        if (! $rows->contains(fn (DvSeries $s) => $s->year === $this->currentYear())) {
            array_unshift($list, $this->seriesRow($this->currentYear(), 1, null, 0, 0, false));
        }

        return $list;
    }

    public function voidedNumbers(string $search = '', int $perPage = 15): LengthAwarePaginator
    {
        $query = DvNumber::query()
            ->with('voidedBy:id,name')
            ->where('status', DvNumberStatus::Void->value)
            ->orderByDesc('voided_at')
            ->orderByDesc('id');

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('void_reason', 'like', $like));
        }

        return $query->paginate($perPage)->withQueryString()->through(fn (DvNumber $n) => [
            'id' => $n->id,
            'number' => $n->number,
            'void_reason' => $n->void_reason,
            'voided_by' => $n->voidedBy?->name,
            'voided_at' => $n->voided_at ? DisplayTime::format($n->voided_at) : null,
            'voucher_id' => $n->disbursement_voucher_id,
        ]);
    }

    public function currentYear(): int
    {
        return (int) now()->setTimezone((string) config('mms.display_timezone', 'Asia/Manila'))->format('Y');
    }

    // ---- internals -------------------------------------------------------------------------------

    /** Finds the year's series row with a lock, creating it (next number 1) the first time. Call inside a transaction. */
    private function lockedSeries(int $year): DvSeries
    {
        $find = fn () => DvSeries::query()->where('year', $year)->lockForUpdate()->first();
        $series = $find();

        if ($series === null) {
            try {
                (new DvSeries)->forceFill(['year' => $year, 'next_number' => 1])->save();
            } catch (UniqueConstraintViolationException) {
                // Someone created it a moment ago; read theirs below.
            }

            $series = $find();
        }

        return $series;
    }

    private function duplicate(?DvNumber $existing): ValidationException
    {
        $number = $existing?->number ?? 'This DV number';

        return ValidationException::withMessages([
            'dv_number' => $existing?->status === DvNumberStatus::Void
                ? "DV number {$number} was voided earlier and can never be used again."
                : "DV number {$number} is already in use.",
        ]);
    }

    private function checkedYear(int $year): int
    {
        if ($year < 2000 || $year > 2099) {
            throw ValidationException::withMessages(['year' => 'The year must be between 2000 and 2099.']);
        }

        return $year;
    }

    /** @return array<string, mixed> */
    private function seriesRow(int $year, int $next, ?int $highest, int $used, int $void, bool $exists): array
    {
        return [
            'year' => $year,
            'next_number' => $next,
            'next_formatted' => DvNumberFormat::format($year, $next),
            'last_recorded' => $highest !== null ? DvNumberFormat::format($year, $highest) : null,
            'used_count' => $used,
            'void_count' => $void,
            'exists' => $exists,
        ];
    }
}
