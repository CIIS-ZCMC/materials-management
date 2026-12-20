<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChoosePoChecklistFormRequest;
use App\Http\Requests\SavePoChecklistRemarksRequest;
use App\Http\Requests\SavePoChecklistRequest;
use App\Models\PurchaseOrder;
use App\Services\PoChecklistService;
use Illuminate\Http\RedirectResponse;

class PoChecklistController extends Controller
{
    public function __construct(private readonly PoChecklistService $service) {}

    public function save(SavePoChecklistRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->service->save($purchaseOrder, $request->validated('items'), $request->validated('reason'), $request->user());

        return back()->with('success', 'Checklist saved.');
    }

    /** Step 4.8c: pick another Procurement checklist form for this PO (or "auto"). */
    public function chooseForm(ChoosePoChecklistFormRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $hidden = $this->service->chooseForm($purchaseOrder, $request->validated('form'), $request->validated('reason'), $request->user());

        return back()->with('success', $hidden > 0
            ? "Checklist form changed. {$hidden} marked paper(s) are not in the new form and are hidden; they come back if you switch back."
            : 'Checklist form changed.');
    }

    /** Step 4.8c: the Remarks box of the paper form. */
    public function saveRemarks(SavePoChecklistRemarksRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->service->saveRemarks($purchaseOrder, $request->validated('remarks'), $request->validated('reason'), $request->user());

        return back()->with('success', 'Remarks saved.');
    }
}
