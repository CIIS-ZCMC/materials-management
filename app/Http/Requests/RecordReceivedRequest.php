<?php

namespace App\Http\Requests;

use App\Support\DisplayTime;
use App\Support\ReplacementRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Step 8.2b: the replacement was received (replacement.receive): the date and optional remarks. R5: the re-inspection fields are
 * accepted only while mms.replacement.reinspection_required is true (it is false, so they are ignored today).
 */
class RecordReceivedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canReceive($this->user());
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (['remarks', 'inspection_remarks'] as $key) {
            if (is_string($this->input($key))) {
                $merge[$key] = trim($this->input($key)) === '' ? null : trim($this->input($key));
            }
        }

        $this->merge($merge);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()],
            'remarks' => ['nullable', 'string', 'max:'.(int) config('mms.replacement.reason_max', 1000)],
        ];

        if (config('mms.replacement.reinspection_required', false)) {
            $rules['inspected_on'] = ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()];
            $rules['inspection_remarks'] = ['nullable', 'string', 'max:'.(int) config('mms.replacement.reason_max', 1000)];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'received_on.required' => 'Enter the date the replacement was received.',
            'received_on.before_or_equal' => 'The date cannot be in the future.',
        ];
    }
}
