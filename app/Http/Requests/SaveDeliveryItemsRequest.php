<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Step 6.1: several PO lines in one save. Who may: delivery.update-items (the PO Reviewer job).
 * The shape is checked here; the exact decimals, the PO of each line, one quantity per line per delivery and the
 * over-delivery rule are checked again by DeliveryItemService under the row locks.
 *
 * lines[]: { po_item_id, quantity, over_delivery (optional), over_delivery_reason (optional) }
 * Step 6.1b: there is no date per line any more; the row takes the DELIVERY's date received. A delivered_on sent by an old
 * client is not validated and not used.
 *
 * Step 6.4: all_lines_entered (the Reviewer says these are all the items of this IAR) and amount_remark. Whether the remark is
 * REQUIRED depends on the value of the delivery, so DeliveryItemService decides it under the locks. With all_lines_entered
 * ticked, "lines" may be empty (a remark can be saved for lines entered earlier); the Service refuses a save that has nothing to save.
 */
class SaveDeliveryItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('delivery.update-items');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'all_lines_entered' => ['sometimes', 'boolean'],
            'amount_remark' => ['nullable', 'string', 'max:500'],
            'lines' => $this->boolean('all_lines_entered') ? ['sometimes', 'array', 'max:200'] : ['required', 'array', 'min:1', 'max:200'],
            'lines.*.po_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'lines.*.over_delivery' => ['sometimes', 'boolean'],
            'lines.*.over_delivery_reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Choose at least one PO line to update.',
            'lines.min' => 'Choose at least one PO line to update.',
            'lines.*.quantity.required' => 'Enter the quantity delivered.',
            'lines.*.quantity.regex' => 'Enter the quantity delivered with up to 3 decimals, for example 2.5.',
            'amount_remark.max' => 'The remark can be at most 500 characters.',
            'lines.*.over_delivery_reason.max' => 'The over-delivery reason can be at most 500 characters.',
        ];
    }
}
