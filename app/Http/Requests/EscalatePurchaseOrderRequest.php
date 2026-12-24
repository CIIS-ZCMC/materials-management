<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EscalatePurchaseOrderRequest extends FormRequest
{
    /** Permission only. The PO state rule is checked by the Service under a row lock. */
    public function authorize(): bool
    {
        return $this->user()?->can('po.escalate') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:'.config('mms.review.return_reason_min', 5), 'max:500'],
            // Step 4.8a-2: what needs correcting. Optional, so it never blocks a return.
            'needs' => ['nullable', 'array'],
            'needs.*' => ['string', 'distinct', 'in:details,documents'],
            // Step 4.8i: the papers the Reviewer ticked, each with an optional note. Optional too.
            'papers' => ['nullable', 'array', 'max:100'],
            'papers.*.key' => ['required', 'string', 'max:60', 'distinct'],
            'papers.*.note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Enter the reason: what should Procurement correct?',
            'reason.min' => 'Write a little more: the reason needs at least :min characters.',
            'reason.max' => 'The reason can have at most 500 characters.',
        ];
    }
}