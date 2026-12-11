<?php

namespace App\Contracts;

use App\Models\TerminationRequest;
use Illuminate\Support\Collection;

interface TerminationRequestRepositoryInterface
{
    /** Every request of a PO, newest first, with the people who acted on it. */
    public function forPurchaseOrder(int $poId): Collection;

    /** The request that is still open (not withdrawn, not disapproved, not finalized), or null. */
    public function openFor(int $poId): ?TerminationRequest;

    /** Re-reads one request with a row lock (call inside a transaction, after the PO is locked). */
    public function findLocked(int $id): TerminationRequest;

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): TerminationRequest;
}
