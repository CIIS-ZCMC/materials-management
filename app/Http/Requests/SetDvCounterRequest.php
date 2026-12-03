<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Admin: set the DV counter of a year (step 7.2). Needs dv.manage-numbers. */
class SetDvCounterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('dv.manage-numbers');
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2099'],
            'next_number' => ['required', 'integer', 'min:1', 'max:999999'],
        ];
    }

    public function messages(): array
    {
        return ['next_number.required' => 'Enter the next number (digits only).', 'next_number.integer' => 'Enter the next number (digits only).'];
    }
}
