<?php

namespace App\Http\Requests;

use App\Enums\PoDocumentType;
use App\Support\PoDocumentChecklist;
use App\Support\ReplacementRule;
use Closure;

/**
 * Step 8.2a: adding the Advance Notice Letter to a REPLACEMENT REQUEST. Same shape, size and total checks as the delivery
 * upload (groups[i][type] + groups[i][files][]), but only the types of PoDocumentChecklist::replacementTypes(). Permission
 * here (replacement.notify, 403); the stage rule (notice requested first, one active letter) is checked by PoDocumentService
 * under the PO and request locks (error key "form"). The request is the one in the URL, so a file can never be pointed at the
 * PO Bundle, a delivery or a termination request.
 */
class UploadReplacementDocumentRequest extends UploadDeliveryDocumentRequest
{
    public function authorize(): bool
    {
        return ReplacementRule::canHandleFiles($this->user());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'groups' => ['required', 'array', 'min:1'],
            'groups.*.type' => ['required', 'string', 'distinct', $this->replacementTypeRule()],
            'groups.*.files' => ['required', 'array', 'min:1'],
            'groups.*.files.*' => ['required', 'file', 'max:'.(int) config('mms.uploads.max_size_kb')],
        ];
    }

    private function replacementTypeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $type = is_string($value) ? PoDocumentType::tryFrom($value) : null;

            if ($type === null) {
                $fail('That document type is not known. Choose one from the list.');

                return;
            }

            if (! PoDocumentChecklist::isReplacementType($type->value)) {
                $fail("{$type->label()} documents cannot be added to a replacement request. Choose a type from the list.");

                return;
            }

            // The letter needs replacement.notify, the signed Pull-Out Form needs replacement.pullout-form.
            if (! ReplacementRule::canUploadType($this->user(), $type->value)) {
                $fail("You do not have permission to add {$type->label()} files.");
            }
        };
    }
}
