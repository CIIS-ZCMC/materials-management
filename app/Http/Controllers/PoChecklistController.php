<?php

namespace App\Http\Controllers;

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
}
