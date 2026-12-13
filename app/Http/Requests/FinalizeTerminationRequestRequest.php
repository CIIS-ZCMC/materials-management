<?php

namespace App\Http\Requests;

use App\Support\DisplayTime;
use App\Support\TerminationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Step 8.1b: finalize a termination request (cancel.finalize): the PO becomes Cancelled or Terminated.
 *   outcome             cancelled | terminated (config mms.termination.kinds)
 *   notice_received_on  the date the Notice of Termination was received from Legal; not in the future
 *                       (not before the decision date: checked in the Service, which knows the request)
 *   reason              required, the reason of the status change (mms.termination.reason_min / reason_max)
 */
class FinalizeTerminationRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return TerminationRule::canDecide($this->user());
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
        $min = (int) config('mms.termination.reason_min', 5);
        $max = (int) config('mms.termination.reason_max', 1000);

        return [
            'outcome' => ['required', Rule::in(array_keys((array) config('mms.termination.kinds')))],
            'notice_received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()],
            'reason' => ['required', 'string', "min:{$min}", "max:{$max}"],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'outcome.required' => 'Choose Cancel or Terminate.',
            'notice_received_on.required' => 'Enter the date the Notice of Termination was received.',
            'notice_received_on.before_or_equal' => 'The date cannot be in the future.',
            'reason.required' => 'Enter the reason for cancelling or terminating the PO.',
        ];
    }
}
