<?php

namespace App\Services;

use App\Enums\DeliverySignatoryRole;
use App\Enums\DvStatus;
use App\Models\DisbursementVoucher;
use App\Models\DvTransmittal;
use App\Models\User;
use App\Support\DvAmountRule;
use App\Support\Print\AmountInWords;
use App\Support\Print\DvForm;
use App\Support\Print\Fonts;
use App\Support\Print\Paper;
use App\Support\Print\Renderer;
use App\Support\Print\TransmittalForm;
use Illuminate\Support\Facades\DB;

/**
 * Prints the DV and the IAR Transmittal (step 7.2b, CONTEXT.md decision 40 applied to Part 4).
 *
 * Only reads stored data and the fixed texts of config/mms.php ("dv.print.*", "print.header_13"). A value the system does not hold prints
 * EMPTY; nothing is invented. The PDF is generated on every call and is NOT stored. The caller (DvPrintController) checks the Policy and
 * writes the audit event; recordPrint() is the only method that changes data (the print time and the day's transmittal).
 */
final class DvPrintService
{
    public function __construct(private readonly Renderer $renderer) {}

    // ---- the DV -----------------------------------------------------------------------------------

    /** @return array{html: string, pages: int, warnings: list<string>, paper: string, filename: string, form: string} */
    public function buildVoucher(DisbursementVoucher $dv): array
    {
        $paper = Paper::get($this->paperKey());
        $built = (new DvForm($this->fonts(), $this->assets()))->build($this->voucherModel($dv), $paper);

        return [
            'html' => $built['html'],
            'pages' => $built['pages'],
            'warnings' => $built['warnings'],
            'paper' => $paper['key'],
            'filename' => trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', 'DV-'.$dv->number()), '-').'.pdf',
            'form' => (string) config('mms.dv.print.dv_form.no'),
        ];
    }

    /** @return array{pdf: string, pages: int, planned_pages: int, warnings: list<string>, paper: string, filename: string, form: string} */
    public function voucherPdf(DisbursementVoucher $dv): array
    {
        return $this->render($this->buildVoucher($dv));
    }

    /**
     * After a successful print: a DRAFT DV gets its print time and joins the transmittal of the day (D3). A DV that is already past
     * Draft is only reprinted: nothing changes. A DV that Finance returned and that is printed again joins the new day's
     * transmittal with the remark RETURN. Never joins the same transmittal twice.
     *
     * @return array{transmittal_id: int|null, joined: bool}
     */
    public function recordPrint(DisbursementVoucher $voucher, User $actor): array
    {
        return DB::transaction(function () use ($voucher, $actor): array {
            $dv = DisbursementVoucher::query()->whereKey($voucher->getKey())->lockForUpdate()->firstOrFail();

            if ($dv->status !== DvStatus::Draft) {
                return ['transmittal_id' => null, 'joined' => false];
            }

            $today = now()->setTimezone((string) config('mms.display_timezone', 'Asia/Manila'))->toDateString();
            $perDv = config('mms.dv.transmittal.mode', 'daily_batch') === 'per_dv';

            $transmittal = $perDv ? null : DvTransmittal::query()->whereDate('transmittal_date', $today)->orderBy('id')->first();

            if ($transmittal === null) {
                $transmittal = new DvTransmittal;
                $transmittal->forceFill(['transmittal_date' => $today, 'created_by' => $actor->getKey()])->save();
            }

            $joined = ! DB::table('dv_transmittal_items')
                ->where('dv_transmittal_id', $transmittal->id)
                ->where('disbursement_voucher_id', $dv->id)
                ->exists();

            if ($joined) {
                $returned = $dv->sent_to_finance_at !== null;
                $transmittal->vouchers()->attach($dv->id, ['remarks' => $returned ? (string) config('mms.dv.print.remark_return', 'RETURN') : null]);
            }

            $dv->forceFill(['printed_at' => now()])->save();

            return ['transmittal_id' => $transmittal->id, 'joined' => $joined];
        });
    }

    // ---- the transmittal --------------------------------------------------------------------------

    /** @return array{html: string, pages: int, warnings: list<string>, paper: string, filename: string, form: string, rows: int} */
    public function buildTransmittal(DvTransmittal $transmittal): array
    {
        $paper = Paper::get($this->paperKey());
        $model = $this->transmittalModel($transmittal);
        $built = (new TransmittalForm($this->fonts(), $this->assets()))->build($model, $paper);

        return [
            'html' => $built['html'],
            'pages' => $built['pages'],
            'warnings' => $built['warnings'],
            'paper' => $paper['key'],
            'filename' => 'IAR-Transmittal-'.$transmittal->transmittal_date->toDateString().'-'.$transmittal->id.'.pdf',
            'form' => (string) config('mms.dv.print.transmittal_form.no'),
            'rows' => count($model['rows']),
        ];
    }

    /** @return array{pdf: string, pages: int, planned_pages: int, warnings: list<string>, paper: string, filename: string, form: string, rows: int} */
    public function transmittalPdf(DvTransmittal $transmittal): array
    {
        $built = $this->buildTransmittal($transmittal);

        return $this->render($built) + ['rows' => $built['rows']];
    }

    // ---- view models ------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function voucherModel(DisbursementVoucher $dv): array
    {
        $dv->load(['dvNumber', 'deliveries.signatories', 'deductions']);

        $due = DvAmountRule::dueCents((int) $dv->gross_cents, DvAmountRule::deductionsCents($dv->deductions));

        // A. Requisitioner / End-User: the end-user typed on the deliveries, only when they all name the same person.
        $endUsers = $dv->deliveries
            ->flatMap(fn ($delivery) => $delivery->signatories->where('role', DeliverySignatoryRole::EndUser)->pluck('name'))
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique()
            ->values();

        return [
            'title' => 'DV '.$dv->number(),
            'header' => array_values((array) config('mms.print.header_13', [])),
            'form' => (array) config('mms.dv.print.dv_form', []),
            'number' => $dv->number(),
            'date' => $dv->dv_date->format('m/d/Y'),
            'fund_cluster' => (string) $dv->fund_cluster,
            'mode' => (string) $dv->mode_of_payment,
            'mode_other' => (string) $dv->mode_other,
            'payee' => ['name' => (string) $dv->payee_name, 'address' => (string) $dv->payee_address, 'tin' => (string) $dv->payee_tin],
            'ors' => (string) $dv->ors_burs_no,
            'responsibility_center' => (string) $dv->responsibility_center,
            'mfo_pap' => (string) $dv->mfo_pap,
            'particulars' => (string) $dv->particulars,
            'pr_no' => (string) $dv->pr_no,
            'po_no' => (string) $dv->po_no,
            'invoices' => $dv->deliveries->pluck('invoice_no')->filter()->unique()->implode(', '),
            'iars' => $dv->deliveries->pluck('iar_number')->filter()->implode(', '),
            'gross' => (int) $dv->gross_cents,
            'deductions' => $dv->deductions->map(fn ($d) => ['label' => (string) $d->label, 'amount_cents' => (int) $d->amount_cents])->all(),
            'deduction_lines' => (int) config('mms.dv.print.deduction_lines', 5),
            'due' => $due,
            'words' => AmountInWords::amount($due),
            'end_user' => $endUsers->count() === 1 ? (string) $endUsers->first() : '',
            'accountant' => ['name' => (string) $dv->accountant_name, 'position' => (string) $dv->accountant_position],
            'accountant_caption' => (string) config('mms.dv.print.accountant_caption', ''),
            'approver' => ['name' => (string) $dv->approver_name, 'position' => (string) $dv->approver_position],
        ];
    }

    /** @return array<string, mixed> */
    private function transmittalModel(DvTransmittal $transmittal): array
    {
        $vouchers = $transmittal->vouchers()
            ->where('disbursement_vouchers.status', '!=', DvStatus::Voided->value)
            ->orderBy('dv_transmittal_items.id')
            ->get();

        return [
            'title' => 'IAR Transmittal '.$transmittal->transmittal_date->toDateString(),
            'header' => array_values((array) config('mms.print.header_13', [])),
            'form' => (array) config('mms.dv.print.transmittal_form', []),
            'date' => mb_strtoupper($transmittal->transmittal_date->format('F j, Y')),
            'rows' => $vouchers->map(fn (DisbursementVoucher $v) => [
                'supplier' => (string) $v->payee_name,
                'ors' => (string) $v->ors_burs_no,
                'po' => (string) $v->po_no,
                'amount_cents' => (int) $v->gross_cents,
                'remarks' => (string) ($v->pivot->remarks ?? ''),
            ])->values()->all(),
        ];
    }

    // ---- internals --------------------------------------------------------------------------------

    /**
     * @param  array{html: string, pages: int, warnings: list<string>, paper: string, filename: string, form: string}  $built
     * @return array{pdf: string, pages: int, planned_pages: int, warnings: list<string>, paper: string, filename: string, form: string}
     */
    private function render(array $built): array
    {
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

    private function fonts(): Fonts
    {
        return new Fonts(resource_path('fonts'));
    }

    private function assets(): string
    {
        return str_replace('\\', '/', public_path('images'));
    }

    /** "a4" (the forms are A4) or "bond": config dv.print.paper, MMS_DV_PRINT_PAPER in .env. */
    private function paperKey(): string
    {
        $key = strtolower((string) config('mms.dv.print.paper', 'a4'));

        return in_array($key, ['a4', 'bond'], true) ? $key : 'a4';
    }
}
