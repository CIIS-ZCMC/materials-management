<?php

namespace App\Http\Requests;

use App\Support\DisplayTime;
use App\Support\TerminationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Step 8.1a: the end-user's request for a Notice of Termination, typed in by MMS (cancel.initiate). The PO rules are in the Service. */
class StoreTerminationRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return TerminationRule::canInitiate($this->user());
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect(['requester_name', 'requester_office', 'reason', 'support_note', 'proposed_kind'])
            ->filter(fn ($key) => is_string($this->input($key)))
            ->mapWithKeys(fn ($key) => [$key => trim($this->input($key)) === '' ? null : trim($this->input($key))])
            ->all());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $min = (int) config('mms.termination.reason_min', 5);
        $max = (int) config('mms.termination.reason_max', 1000);

        return [
            'requester_name' => ['required', 'string', 'max:150'],
            'requester_office' => ['nullable', 'string', 'max:150'],
            'requested_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()],
            'reason' => ['required', 'string', "min:{$min}", "max:{$max}"],
            'support_note' => ['nullable', 'string', "max:{$max}"],
            'proposed_kind' => ['nullable', Rule::in(array_keys((array) config('mms.termination.kinds')))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'requester_name.required' => 'Enter the name of the end-user who asked for the termination.',
            'requested_on.required' => 'Enter the date the request was received.',
            'requested_on.before_or_equal' => 'The request date cannot be in the future.',
            'reason.required' => 'Enter the reason for the Recommendation to Terminate.',
        ];
    }
}
