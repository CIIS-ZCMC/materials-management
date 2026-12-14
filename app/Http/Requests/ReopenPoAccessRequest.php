<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Step 8.3b: po.reopen only (the Head of MMS). The PO state rule is checked by PoAccessReopenService under the row lock. */
class ReopenPoAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('po.reopen') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            // Where to go afterwards: the Delays page when the button was pressed there, otherwise the PO page.
            'return_to' => ['nullable', 'in:delays'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => 'Enter the reason for reopening this PO.',
            'reason.min' => 'The reason needs at least 10 characters.',
            'reason.max' => 'The reason can have at most 500 characters.',
        ];
    }
}
