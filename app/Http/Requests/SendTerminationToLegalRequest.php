<?php

namespace App\Http\Requests;

use App\Support\TerminationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.1b: "Send to Legal" (cancel.initiate). No fields; the stage rule is in the Service. */
class SendTerminationToLegalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return TerminationRule::canInitiate($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
