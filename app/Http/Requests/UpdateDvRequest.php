<?php

namespace App\Http\Requests;

use App\Support\DisplayTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Edit a draft DV (step 7.2). The Policy checks dv.prepare and that the DV is a draft. Money is typed in pesos (e.g. 1250.50). */
class UpdateDvRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('update', $this->route('voucher'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $money = ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/'];

        return [
            'dv_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()],
            'fund_cluster' => ['nullable', 'string', 'max:50'],
            'mode_of_payment' => ['nullable', 'string', 'max:30'],
            'mode_other' => ['nullable', 'string', 'max:100'],
            'payee_name' => ['required', 'string', 'max:255'],
            'payee_address' => ['nullable', 'string', 'max:500'],
            'payee_tin' => ['nullable', 'string', 'max:50'],
            'ors_burs_no' => ['nullable', 'string', 'max:100'],
            'responsibility_center' => ['nullable', 'string', 'max:100'],
            'mfo_pap' => ['nullable', 'string', 'max:100'],
            'particulars' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'tax_type' => ['required', 'string', 'max:20'],
            'supply_type' => ['required', 'string', 'max:40'],
            'gross' => $money,
            'with_retention' => ['sometimes', 'boolean'],
            'resuggest' => ['sometimes', 'boolean'],
            'deductions' => ['sometimes', 'array', 'max:20'],
            'deductions.*.kind' => ['nullable', 'string', 'max:30'],
            'deductions.*.label' => ['required', 'string', 'max:100'],
            'deductions.*.amount' => $money,
        ];
    }

    public function messages(): array
    {
        return [
            'gross.regex' => 'Enter the gross amount in pesos, like 1250.50.',
            'deductions.*.amount.regex' => 'Enter the deduction in pesos, like 1250.50.',
            'deductions.*.label.required' => 'Write what this deduction is for.',
            'payee_name.required' => 'The payee name cannot be empty.',
            'dv_date.before_or_equal' => 'The DV date cannot be in the future.',
        ];
    }
}
