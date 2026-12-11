<?php

namespace App\Http\Requests;

use App\Support\TerminationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.1a: MMS withdraws a request before the decision (cancel.initiate). A reason is required. */
class WithdrawTerminationRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return TerminationRule::canInitiate($this->user());
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:'.(int) config('mms.termination.reason_min', 5), 'max:'.(int) config('mms.termination.reason_max', 1000)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.required' => 'Enter why the termination request is withdrawn.'];
    }
}
