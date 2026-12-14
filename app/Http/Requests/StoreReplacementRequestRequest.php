<?php

namespace App\Http\Requests;

use App\Support\DisplayTime;
use App\Support\Quantity;
use App\Support\ReplacementRule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Step 8.2a: MMS records that delivered items must be replaced (replacement.initiate).
 * The shape is checked here; whether each row exists and has enough quantity left is checked by
 * ReplacementRule::lineErrors() in the Service, under the PO row lock.
 */
class StoreReplacementRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canInitiate($this->user());
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (['reason', 'supplier_contact_note'] as $key) {
            if (is_string($this->input($key))) {
                $merge[$key] = trim($this->input($key)) === '' ? null : trim($this->input($key));
            }
        }

        if (is_array($this->input('lines'))) {
            $merge['lines'] = collect($this->input('lines'))
                ->filter(fn ($line) => is_array($line))
                ->map(fn (array $line) => [
                    'delivery_item_id' => $line['delivery_item_id'] ?? null,
                    'quantity' => trim((string) ($line['quantity'] ?? '')),
                    'remarks' => isset($line['remarks']) && trim((string) $line['remarks']) !== '' ? trim((string) $line['remarks']) : null,
                ])
                ->values()
                ->all();
        }

        $this->merge($merge);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $min = (int) config('mms.replacement.reason_min', 5);
        $max = (int) config('mms.replacement.reason_max', 1000);

        return [
            'reason' => ['required', 'string', "min:{$min}", "max:{$max}"],
            'supplier_contacted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(DisplayTime::timezone())->toDateString()],
            'supplier_contact_note' => ['nullable', 'string', "max:{$max}"],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.delivery_item_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! Quantity::isValidInput(trim((string) $value))) {
                    $fail('Enter a quantity above zero, with at most 3 decimals.');
                }
            }],
            'lines.*.remarks' => ['nullable', 'string', 'max:300'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => 'Write what is wrong with the delivered items.',
            'supplier_contacted_on.required' => 'Enter the date MMS contacted the supplier.',
            'supplier_contacted_on.before_or_equal' => 'The contact date cannot be in the future.',
            'lines.required' => 'Choose at least one delivered item to replace.',
            'lines.min' => 'Choose at least one delivered item to replace.',
            'lines.*.delivery_item_id.distinct' => 'The same delivered row is chosen twice.',
        ];
    }
}
