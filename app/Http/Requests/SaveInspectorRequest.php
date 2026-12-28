<?php

namespace App\Http\Requests;

use App\Models\Inspector;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveInspectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        $inspector = $this->route('inspector');

        return $inspector instanceof Inspector
            ? $this->user()->can('update', $inspector)
            : $this->user()->can('create', Inspector::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $inspector = $this->route('inspector');
        $ignoreId = $inspector instanceof Inspector ? $inspector->id : null;

        return [
            // 150: a delivery stores at most that many characters for a person.
            'name' => ['required', 'string', 'max:150', Rule::unique('inspectors', 'name')->ignore($ignoreId)],
            'position' => ['nullable', 'string', 'max:150'],
            'area' => ['nullable', 'string', 'max:255'],
            'groups' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.unique' => 'An inspector with this name is already on the list.'];
    }
}
