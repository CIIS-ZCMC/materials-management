<?php

namespace App\Http\Requests;

use App\Enums\PoDocumentType;
use App\Models\PurchaseOrder;
use App\Services\PoDocumentService;
use App\Services\PoDocumentSectionService;
use App\Support\PoDocumentChecklist;
use App\Support\PoDocumentRule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * Adding files to a PO (steps 4.2, 4.2b and 4.2c). PurchaseOrderPolicy::uploadDocument
 * decides: po.upload-files, and the PO must be draft, uploaded or escalated (403 with a
 * message otherwise).
 *
 * Step 4.2c: one request carries groups, each a document type and its files:
 *   groups[i][type]      a type of stage "po" (PoDocumentChecklist::selectable), once per request,
 *                        or "single_paper" (step 4.8e), once per paper
 *   groups[i][paper]     only for "single_paper": a paper of this PO's checklist
 *   groups[i][files][]   one or more files
 * Here only the shape, the type, the size of each file and the totals are checked; the real content
 * checks (PDF, JPG, PNG, HEIC, interlaced PNG, qpdf) are in PoDocumentService::uploadMany().
 * Step 4.8j: after verification the same request adds LATE papers: it needs "late_reason", and Procurement or the
 * PO Reviewer may send it (PurchaseOrderPolicy::addLateDocument).
 *
 * Errors come back under groups.i.type, groups.i.files, groups.i.files.j and "groups" (the totals).
 */
class UploadPoDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $purchaseOrder = $this->route('purchaseOrder');

        if (! $purchaseOrder instanceof PurchaseOrder) {
            return false;
        }

        // Throws the 403 (with the Policy's message) when denied.
        Gate::authorize(PoDocumentRule::acceptsLateAdd($purchaseOrder) ? 'addLateDocument' : 'uploadDocument', $purchaseOrder);

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $purchaseOrder = $this->route('purchaseOrder');
        $late = $purchaseOrder instanceof PurchaseOrder && PoDocumentRule::acceptsLateAdd($purchaseOrder);

        return [
            'late_reason' => $late ? ['required', 'string', 'min:'.PoDocumentRule::lateReasonMin(), 'max:500'] : ['nullable', 'string'],
            'groups' => ['required', 'array', 'min:1'],
            'groups.*.type' => ['required', 'string', $this->typeRule()],
            'groups.*.paper' => ['nullable', 'string', 'max:60', 'required_if:groups.*.type,'.PoDocumentType::SinglePaper->value],
            'groups.*.files' => ['required', 'array', 'min:1'],
            'groups.*.files.*' => ['required', 'file', 'max:'.(int) config('mms.uploads.max_size_kb')],
        ];
    }

    /** Total number of files and total size of the whole request. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->checkRepeats($validator);

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $files = $this->uploadedFiles();
            $maxFiles = (int) config('mms.uploads.max_files_per_request');
            $maxKb = (int) config('mms.uploads.max_request_kb');

            if ($maxFiles > 0 && count($files) > $maxFiles) {
                $validator->errors()->add('groups', "Too many files at once. Upload at most {$maxFiles} files in one go; you chose ".count($files).'.');

                return;
            }

            $totalKb = array_sum(array_map(fn (UploadedFile $file) => (int) ceil(((int) $file->getSize()) / 1024), $files));

            if ($maxKb > 0 && $totalKb > $maxKb) {
                $validator->errors()->add('groups', 'The files together are too big ('.number_format($totalKb / 1024, 1).' MB). The limit is '.number_format($maxKb / 1024, 0).' MB for one upload; upload some of the files separately.');
            }
        });
    }

    /** A type may be chosen once per upload; "single_paper" once per paper (step 4.8e). */
    private function checkRepeats(Validator $validator): void
    {
        $seen = [];
        $papers = null;

        foreach ((array) $this->input('groups') as $i => $group) {
            $type = is_array($group) && is_string($group['type'] ?? null) ? $group['type'] : '';
            $single = $type === PoDocumentType::SinglePaper->value;
            $paper = $single && is_string($group['paper'] ?? null) ? $group['paper'] : '';

            if ($type === '') {
                continue;
            }

            if ($single && $paper !== '') {
                $papers ??= PoDocumentSectionService::paperChoices($this->route('purchaseOrder'));

                if (! isset($papers[$paper])) {
                    $validator->errors()->add("groups.{$i}.paper", 'This paper is not in the checklist of this PO.');
                }
            }

            if (isset($seen["{$type}:{$paper}"])) {
                $validator->errors()->add($single ? "groups.{$i}.paper" : "groups.{$i}.type", $single
                    ? 'This paper is already in another row. Put all its files in one row.'
                    : 'Each document type can be chosen once in the same upload. Put all the files of that type in one row.');
            }

            $seen["{$type}:{$paper}"] = true;
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $uploadFailed = 'The file could not be uploaded. It may be bigger than the server allows; ask IT to check the PHP upload limits.';

        return [
            'late_reason.required' => 'This PO is already verified. Say why this paper is added now.',
            'late_reason.min' => 'The reason is too short. Write at least :min characters.',
            'groups.required' => 'Choose a document type and at least one file.',
            'groups.array' => 'Choose a document type and at least one file.',
            'groups.min' => 'Choose a document type and at least one file.',
            'groups.*.type.required' => 'Choose the document type.',
            'groups.*.paper.required_if' => 'Choose which paper these files are.',
            'groups.*.files.required' => 'Choose at least one file for this type.',
            'groups.*.files.array' => 'Choose at least one file for this type.',
            'groups.*.files.min' => 'Choose at least one file for this type.',
            'groups.*.files.*.required' => 'Choose at least one file for this type.',
            'groups.*.files.*.file' => $uploadFailed,
            'groups.*.files.*.uploaded' => $uploadFailed,
            'groups.*.files.*.max' => 'The file is too large. The limit is '.PoDocumentService::maxMegabytes().' MB per file.',
        ];
    }

    /** A known type that belongs to this stage ("po"); delivery and other types are refused with their own message. */
    private function typeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $type = is_string($value) ? PoDocumentType::tryFrom($value) : null;

            if ($type === null) {
                $fail('That document type is not known. Choose one from the list.');

                return;
            }

            if ($type !== PoDocumentType::SinglePaper && ! PoDocumentChecklist::isSelectable($type->value)) {
                $fail("{$type->label()} documents cannot be added here. Choose a type from the list.");
            }
        };
    }

    /** @return list<UploadedFile> every uploaded file of every group */
    private function uploadedFiles(): array
    {
        $found = [];
        $files = $this->allFiles();

        array_walk_recursive($files, function (mixed $item) use (&$found): void {
            if ($item instanceof UploadedFile) {
                $found[] = $item;
            }
        });

        return $found;
    }
}