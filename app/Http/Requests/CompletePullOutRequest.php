<?php

namespace App\Http\Requests;

use App\Support\ReplacementRule;
use Illuminate\Foundation\Http\FormRequest;

/** Step 8.2b: "Complete the Pull-Out Form" (replacement.pullout-form). A confirmation only; the rule is checked in the Service. */
class CompletePullOutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canPullOut($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
