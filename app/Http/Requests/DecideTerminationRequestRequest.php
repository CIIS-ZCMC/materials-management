<?php

namespace App\Http\Requests;

use App\Support\DisplayTime;
use App\Support\TerminationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Step 8.1a: MMS records the approving authority's decision (TerminationRule::canDecide = cancel.finalize). */
class DecideTerminationRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return TerminationRule::canDecide($this->user());
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect(['authority_other', 'decision_reference', 'decision_note'])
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
            'decision' => ['required', Rule::in(['approved', 'disapproved'])],
            'authority' => ['required', Rule::in(array_keys((array) config('mms.termination.authorities')))],
            'authority_other' => ['nullable', 'required_if:authority,other', 'string', 'max:150'],
            'decided_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()],
            'decision_reference' => ['nullable', 'string', 'max:150'],
            'decision_note' => ['nullable', 'required_if:decision,disapproved', 'string', "min:{$min}", "max:{$max}"],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'authority.required' => 'Choose the approving authority.',
            'authority_other.required_if' => 'Type the name or office of the approving authority.',
            'decided_on.before_or_equal' => 'The decision date cannot be in the future.',
            'decision_note.required_if' => 'Enter the reason for the disapproval.',
        ];
    }
}
