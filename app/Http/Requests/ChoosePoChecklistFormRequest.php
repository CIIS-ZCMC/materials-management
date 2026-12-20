<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Step 4.8c. Who may change it, and in which PO status, is checked by PoChecklistService::side(). */
class ChoosePoChecklistFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('view', $this->route('purchaseOrder'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'form' => ['nullable', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
