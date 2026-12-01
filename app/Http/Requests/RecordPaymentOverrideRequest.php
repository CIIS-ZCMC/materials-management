<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** The MMS Head's override (step 7.1). The Policy checks the override permission and what can be overridden. */
class RecordPaymentOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('override', $this->route('paymentReview'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }

    public function messages(): array
    {
        return ['reason.required' => 'Give a reason of 5 to 500 characters.', 'reason.min' => 'Give a reason of 5 to 500 characters.', 'reason.max' => 'Give a reason of 5 to 500 characters.'];
    }
}
