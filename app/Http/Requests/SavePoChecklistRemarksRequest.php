<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Step 4.8c. Who may change it, and in which PO status, is checked by PoChecklistService::side(). */
class SavePoChecklistRemarksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('view', $this->route('purchaseOrder'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'remarks' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
