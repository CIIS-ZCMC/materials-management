<?php

namespace App\Http\Requests;

use App\Enums\PoDocumentType;
use App\Support\PoDocumentChecklist;
use App\Support\TerminationRule;
use Closure;

/**
 * Step 8.1b: adding files to a TERMINATION REQUEST (Notice of Termination, supporting documents). Same shape, size and
 * total checks as the delivery upload (groups[i][type] + groups[i][files][]), but only types of stage "exception"
 * (PoDocumentChecklist::terminationTypes). Permission here (cancel.initiate or cancel.finalize, 403); the stage rule
 * (request open; the Notice only after "Send to Legal") is checked by PoDocumentService under the PO and request locks
 * (error key "form"). The request is the one in the URL, so a file can never be pointed at the PO Bundle or a delivery.
 */
class UploadTerminationDocumentRequest extends UploadDeliveryDocumentRequest
{
    public function authorize(): bool
    {
        return TerminationRule::canHandleFiles($this->user());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'groups' => ['required', 'array', 'min:1'],
            'groups.*.type' => ['required', 'string', 'distinct', $this->terminationTypeRule()],
            'groups.*.files' => ['required', 'array', 'min:1'],
            'groups.*.files.*' => ['required', 'file', 'max:'.(int) config('mms.uploads.max_size_kb')],
        ];
    }

    private function terminationTypeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $type = is_string($value) ? PoDocumentType::tryFrom($value) : null;

            if ($type === null) {
                $fail('That document type is not known. Choose one from the list.');

                return;
            }

            if (! PoDocumentChecklist::isTerminationType($type->value)) {
                $fail("{$type->label()} documents cannot be added to a termination request. Choose a type from the list.");
            }
        };
    }
}
