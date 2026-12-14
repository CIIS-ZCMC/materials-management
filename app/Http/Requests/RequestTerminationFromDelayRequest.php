<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Step 8.3c: "Request Notice to Terminate". Permission here; the past-grace rule is checked by the Service. */
class RequestTerminationFromDelayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('delay.request-termination');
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
        $min = (int) config('mms.termination.reason_min', 5);
        $max = (int) config('mms.termination.reason_max', 1000);

        return ['reason' => ['required', 'string', "min:{$min}", "max:{$max}"]];
    }
}
