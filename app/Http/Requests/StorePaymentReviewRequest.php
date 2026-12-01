<?php

namespace App\Http\Requests;

use App\Models\PaymentReview;
use App\Models\PurchaseOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Start a payment review (step 7.1). The Policy checks dv.review-checklist and the PO rule (403 with the reason). */
class StorePaymentReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        $po = PurchaseOrder::query()->find((int) $this->input('purchase_order_id'));

        return $po !== null && Gate::forUser($this->user())->allows('create', [PaymentReview::class, $po]);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'purchase_order_id' => ['required', 'integer'],
            'delivery_ids' => ['required', 'array', 'min:1'],
            'delivery_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            'delivery_ids.required' => 'Choose at least one delivery.',
            'delivery_ids.min' => 'Choose at least one delivery.',
        ];
    }
}
