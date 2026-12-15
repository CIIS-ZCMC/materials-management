<?php

namespace App\Http\Requests;

use App\Support\DisplayTime;
use App\Support\ReplacementRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.2b: the date the supplier retrieved the item (replacement.receive). The date rules are checked again in the Service. */
class RecordRetrievedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canReceive($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'retrieved_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'retrieved_on.required' => 'Enter the date the supplier retrieved the item.',
            'retrieved_on.before_or_equal' => 'The date cannot be in the future.',
        ];
    }
}
