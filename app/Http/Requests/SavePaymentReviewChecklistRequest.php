<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Mark the supplier checklist (step 7.1). The Policy checks dv.review-checklist and that the review is open. */
class SavePaymentReviewChecklistRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('updateChecklist', $this->route('paymentReview'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.key' => ['required', 'string', 'max:60'],
            'items.*.state' => ['required', 'string', 'max:10'],
            'items.*.note' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
