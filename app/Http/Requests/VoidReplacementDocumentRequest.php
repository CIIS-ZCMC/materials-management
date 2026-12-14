<?php

namespace App\Http\Requests;

use App\Support\ReplacementRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.2a: voiding a wrong file of a replacement request (replacement.notify). Reason 5 to 500 characters. */
class VoidReplacementDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canHandleFiles($this->user());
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
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => 'Write the reason for voiding this file.',
            'reason.min' => 'The reason is too short. Say briefly what is wrong with the file.',
            'reason.max' => 'The reason is too long (500 characters at most).',
        ];
    }
}
