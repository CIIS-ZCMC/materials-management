<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Step 4.8b. Who may mark, and in which PO status, is checked by PoChecklistService::side(). */
class SavePoChecklistRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('view', $this->route('purchaseOrder'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.key' => ['required', 'string', 'max:60', 'distinct'],
            'items.*.state' => ['required', 'string', 'in:ok,missing,na'],
            'items.*.note' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
