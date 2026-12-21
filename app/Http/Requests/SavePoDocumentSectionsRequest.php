<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Step 4.8d. Who may mark, and the rules for the pages, are checked by PoDocumentSectionService (and PoChecklistService::side()). */
class SavePoDocumentSectionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('view', $this->route('purchaseOrder'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'pages' => ['required', 'array', 'max:60'],
            'pages.*' => ['nullable', 'string', 'max:300'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
