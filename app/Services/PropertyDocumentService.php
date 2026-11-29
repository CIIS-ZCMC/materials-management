<?php

namespace App\Services;

use App\Enums\PropertyDocumentStatus;
use App\Enums\PropertyDocumentType;
use App\Exceptions\InvalidStatusTransition;
use App\Models\DeliveryItem;
use App\Models\PropertyDecision;
use App\Models\PropertyDocument;
use App\Models\User;
use App\Support\Audit;
use App\Support\PropertyDocumentRule;
use App\Support\StatusTransition;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issuing and voiding PAR, Sub-PAR and ICS (step 6.2).
 *
 *   issue()  PAR: the PAR and its Sub-PAR are issued together in one transaction (the Sub-PAR user's name, and a position
 *            if known, are typed by hand and saved as a snapshot; temporary, like the inspectors of step 5.2b). Sub-PAR alone: only to re-issue after the Sub-PAR was voided on its
 *            own (for example to name a different user). ICS: one document.
 *   void()   a wrong document is voided with a reason and issued again with a new number, never edited. Voiding a PAR
 *            also voids its Sub-PAR.
 *
 * Locks the decision row first, then the series rows (inside PropertyNumberService). The rule is checked again under
 * the lock. Voids go through StatusTransition. Audit log "property".
 */
class PropertyDocumentService
{
    public function __construct(
        private readonly PropertyNumberService $numbers,
    ) {}

    /**
     * @return list<PropertyDocument> the documents that were issued
     */
    public function issue(
        PropertyDecision $decision,
        PropertyDocumentType $type,
        string $number,
        ?string $subParNumber,
        ?string $userName,
        ?string $userPosition,
        User $actor,
    ): array {
        return DB::transaction(function () use ($decision, $type, $number, $subParNumber, $userName, $userPosition, $actor): array {
            $row = PropertyDecision::query()->whereKey($decision->getKey())->lockForUpdate()->firstOrFail();
            $item = DeliveryItem::query()->with(['delivery', 'poItem.unit'])->findOrFail($row->delivery_item_id);

            $issued = PropertyDocument::query()
                ->where('property_decision_id', $row->id)
                ->where('status', PropertyDocumentStatus::Issued->value)
                ->lockForUpdate()
                ->get();

            $issuedTypes = $issued->pluck('type')->all();

            if ($reason = PropertyDocumentRule::issueBlockReason($row, $item, $type, $issuedTypes)) {
                throw ValidationException::withMessages(['form' => $reason]);
            }

            $year = $this->numbers->currentYear();
            $person = $type === PropertyDocumentType::Ics ? null : $this->typedUser($userName, $userPosition);

            if ($type === PropertyDocumentType::Par && trim((string) $subParNumber) === '') {
                throw ValidationException::withMessages(['sub_par_number' => 'Confirm the Sub-PAR number.']);
            }

            $made = [];

            if ($type === PropertyDocumentType::Par) {
                $par = $this->make($row, $item, PropertyDocumentType::Par, $year, $number, 'number', null, null, $actor);
                $made[] = $par;
                $made[] = $this->make($row, $item, PropertyDocumentType::SubPar, $year, (string) $subParNumber, 'sub_par_number', $par, $person, $actor);
            } elseif ($type === PropertyDocumentType::SubPar) {
                /** @var PropertyDocument $parent */
                $parent = $issued->firstWhere('type', PropertyDocumentType::Par);
                $made[] = $this->make($row, $item, PropertyDocumentType::SubPar, $year, $number, 'number', $parent, $person, $actor);
            } else {
                $made[] = $this->make($row, $item, PropertyDocumentType::Ics, $year, $number, 'number', null, null, $actor);
            }

            return $made;
        });
    }

    /**
     * Voids one document. A PAR takes its issued Sub-PAR with it. Returns every document that was voided.
     *
     * @return list<PropertyDocument>
     */
    public function void(PropertyDocument $document, string $reason, User $actor): array
    {
        $reason = trim($reason);

        if ($error = PropertyDocumentRule::reasonError($reason)) {
            throw ValidationException::withMessages(['reason' => $error]);
        }

        return DB::transaction(function () use ($document, $reason, $actor): array {
            $row = PropertyDocument::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if ($blocked = PropertyDocumentRule::voidDocumentBlockReason($row)) {
                throw ValidationException::withMessages(['form' => $blocked]);
            }

            $voided = [$this->voidOne($row, $reason, $actor)];

            if ($row->type === PropertyDocumentType::Par) {
                $children = PropertyDocument::query()
                    ->where('parent_id', $row->id)
                    ->where('status', PropertyDocumentStatus::Issued->value)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($children as $child) {
                    $voided[] = $this->voidOne($child, "PAR {$row->number} was voided: {$reason}", $actor);
                }
            }

            return $voided;
        });
    }

    // ---- internals -------------------------------------------------------------------------------

    private function voidOne(PropertyDocument $document, string $reason, User $actor): PropertyDocument
    {
        try {
            StatusTransition::apply(
                $document,
                'status',
                PropertyDocumentStatus::Voided,
                reason: $reason,
                extra: [
                    'document_type' => $document->type->label(),
                    'document_number' => $document->number,
                    'delivery_item_id' => $document->decision?->delivery_item_id,
                ],
                log: 'property',
            );
        } catch (InvalidStatusTransition $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        $document->forceFill([
            'void_reason' => $reason,
            'voided_by' => $actor->id,
            'voided_at' => now(),
        ])->save();

        return $document;
    }

    private function make(
        PropertyDecision $decision,
        DeliveryItem $item,
        PropertyDocumentType $type,
        int $year,
        string $number,
        string $field,
        ?PropertyDocument $parent,
        ?array $person,
        User $actor,
    ): PropertyDocument {
        $claim = $this->numbers->claim($type, $year, $number, $field);

        $document = new PropertyDocument;
        $document->forceFill([
            'type' => $type,
            'number' => $claim['number'],
            'property_series_id' => $claim['series']->id,
            'sequence' => $claim['sequence'],
            'property_decision_id' => $decision->id,
            'parent_id' => $parent?->id,
            'status' => PropertyDocumentStatus::Issued,
            'user_person_id' => null,
            'user_employee_no' => null,
            'user_name' => $person['name'] ?? null,
            'user_position' => $person['position'] ?? null,
            'issued_by' => $actor->id,
            'issued_at' => now(),
        ]);

        try {
            $document->save();
        } catch (UniqueConstraintViolationException) {
            throw $this->numbers->duplicateFor($claim['number'], $field);
        }

        Audit::log(
            event: 'property_document_issued',
            subject: $document,
            description: "{$type->label()} {$document->number} issued for ".$item->auditLabel(),
            new: [
                'document' => $type->label(),
                'document_number' => $document->number,
                'sub_par_user' => $person ? $person['name'].($person['position'] !== null ? " ({$person['position']})" : '') : null,
            ],
            extra: [
                'delivery_item_id' => $item->id,
                'delivery_id' => $item->delivery_id,
                'property_decision_id' => $decision->id,
                'parent_id' => $parent?->id,
            ],
            causer: $actor,
            log: 'property',
        );

        return $document;
    }

    /**
     * The Sub-PAR user, typed by hand: a name (2 to 150 characters) and an optional position. Spaces are squeezed.
     * No personnel directory is used for now (temporary, as for the inspectors in step 5.2b).
     *
     * @return array{name: string, position: string|null}
     */
    private function typedUser(?string $name, ?string $position): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        $position = trim((string) preg_replace('/\s+/u', ' ', (string) $position));

        if (mb_strlen($name) < 2) {
            throw ValidationException::withMessages(['user_name' => 'Type the name of the user the Sub-PAR is issued to.']);
        }

        return ['name' => $name, 'position' => $position === '' ? null : $position];
    }
}
