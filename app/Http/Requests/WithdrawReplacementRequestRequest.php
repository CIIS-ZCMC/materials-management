<?php

namespace App\Http\Requests;

use App\Support\ReplacementRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.2a: MMS withdraws a replacement request before the supplier retrieves the item (replacement.initiate). A reason is required. */
class WithdrawReplacementRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canInitiate($this->user());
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
            'reason' => ['required', 'string', 'min:'.(int) config('mms.replacement.reason_min', 5), 'max:'.(int) config('mms.replacement.reason_max', 1000)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.required' => 'Enter why the replacement request is withdrawn.'];
    }
}
