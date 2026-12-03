<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Void a draft or returned DV (step 7.2). The Policy checks dv.prepare and DvRule. */
class VoidDvRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('void', $this->route('voucher'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }

    public function messages(): array
    {
        return ['reason.required' => 'Give a reason of 5 to 500 characters.', 'reason.min' => 'Give a reason of 5 to 500 characters.', 'reason.max' => 'Give a reason of 5 to 500 characters.'];
    }
}
