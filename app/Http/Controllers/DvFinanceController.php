<?php

namespace App\Http\Controllers;

use App\Models\DisbursementVoucher;
use App\Models\DvHandover;
use App\Services\DisbursementVoucherService;
use App\Support\DisplayTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step 7.3a: the handover of the DV package and the Finance steps (PHASE-7-PLAN D10, D11). The Policy decides who may press each button
 * (dv.forward, finance.receive, finance.mark-disbursed, finance.return, dv.prepare); the Service and DvRule check the status again under the locks.
 * PROVISIONAL: the screens say so.
 */
class DvFinanceController extends Controller
{
    public function __construct(private readonly DisbursementVoucherService $service) {}

    public function handover(Request $request, DisbursementVoucher $voucher): RedirectResponse
    {
        Gate::authorize('handover', $voucher);

        $data = $request->validate([
            'handed_at' => ['required', 'date'],
            'received_by_name' => ['required', 'string', 'min:2', 'max:150'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'proof_kind' => ['nullable', 'in:scan,photo'],
            'proof' => ['nullable', 'file'],
        ], [
            'handed_at.required' => 'Enter the date and time of the handover.',
            'received_by_name.required' => 'Type the name of the person at Finance who received the DV.',
        ]);

        $this->service->recordHandover($voucher, $data, $request->file('proof'), $request->user());

        return back()->with('success', 'Handover recorded.');
    }

    public function proof(DvHandover $handover): Response
    {
        Gate::authorize('view', $handover->voucher()->firstOrFail());

        return $this->service->proofResponse($handover);
    }

    public function receive(Request $request, DisbursementVoucher $voucher): RedirectResponse
    {
        Gate::authorize('receive', $voucher);

        $this->service->confirmReceipt($voucher, $request->user());

        return back()->with('success', "Receipt of DV {$voucher->number()} confirmed.");
    }

    public function disburse(Request $request, DisbursementVoucher $voucher): RedirectResponse
    {
        Gate::authorize('disburse', $voucher);

        $today = now(DisplayTime::timezone())->toDateString();

        $data = $request->validate([
            'check_ada_no' => ['nullable', 'string', 'max:100'],
            'payment_date' => ['nullable', 'date', 'before_or_equal:'.$today],
            'bank_name_account' => ['nullable', 'string', 'max:255'],
            'or_no' => ['nullable', 'string', 'max:100'],
            'or_date' => ['nullable', 'date', 'before_or_equal:'.$today],
            'jev_no' => ['nullable', 'string', 'max:100'],
        ], [
            'payment_date.before_or_equal' => 'The date of payment cannot be in the future.',
            'or_date.before_or_equal' => 'The OR date cannot be in the future.',
        ]);

        $this->service->markDisbursed($voucher, $data, $request->user());

        return back()->with('success', "Payment of DV {$voucher->number()} marked as disbursed.");
    }

    public function returnToProcessor(Request $request, DisbursementVoucher $voucher): RedirectResponse
    {
        Gate::authorize('returnToProcessor', $voucher);

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], [
            'reason.required' => 'Write what Finance needs fixed (5 to 500 characters).',
        ]);

        $this->service->returnToProcessor($voucher, $data['reason'], $request->user());

        return back()->with('success', "DV {$voucher->number()} was returned with your remarks.");
    }

    public function reopen(Request $request, DisbursementVoucher $voucher): RedirectResponse
    {
        Gate::authorize('reopen', $voucher);

        $this->service->reopenAsDraft($voucher, $request->user());

        return back()->with('success', "DV {$voucher->number()} is a draft again. Fix it, print it and send it again.");
    }
}
