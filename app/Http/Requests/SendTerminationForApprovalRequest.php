<?php

namespace App\Http\Requests;

use App\Support\TerminationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.1a: "Send for approval" (cancel.initiate). No input: the request's own reason becomes the status reason. */
class SendTerminationForApprovalRequest extends FormRequest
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
