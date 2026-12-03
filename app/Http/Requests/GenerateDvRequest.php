<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Generate a DV from a ready payment review (step 7.2). The Policy checks dv.prepare and DvRule (403 with the reason). */
class GenerateDvRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('generate', [\App\Models\DisbursementVoucher::class, $this->route('paymentReview')]);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'tax_type' => ['required', 'string', 'max:20'],
            'supply_type' => ['required', 'string', 'max:40'],
            'with_retention' => ['sometimes', 'boolean'],
            'dv_number' => ['required', 'string', 'max:30'],
            'dv_date' => ['required', 'date_format:Y-m-d'],
            'fund_cluster' => ['nullable', 'string', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return [
            'tax_type.required' => 'Choose the tax type of the supplier.',
            'supply_type.required' => 'Choose the type of supplies.',
            'dv_number.required' => 'Confirm or type the DV number.',
            'dv_date.required' => 'Enter the DV date.',
            'dv_date.date_format' => 'Enter the DV date as year-month-day.',
        ];
    }
}
