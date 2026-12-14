<?php

namespace App\Http\Requests;

use App\Support\ReplacementRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.2a: "Request advance notice" (replacement.notify). A confirmation only; the rule is checked in the Service. */
class RequestReplacementNoticeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canNotify($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
