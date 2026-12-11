<?php

namespace App\Http\Requests;

use App\Support\TerminationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.1a: MMS verified the report or supporting information (cancel.initiate). The note is optional. */
class VerifyTerminationRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return TerminationRule::canInitiate($this->user());
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('verification_note'))) {
            $this->merge(['verification_note' => trim($this->input('verification_note')) ?: null]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'verification_note' => ['nullable', 'string', 'max:'.(int) config('mms.termination.reason_max', 1000)],
        ];
    }
}
