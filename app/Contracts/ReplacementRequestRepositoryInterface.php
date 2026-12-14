<?php

namespace App\Contracts;

use App\Models\ReplacementRequest;
use Illuminate\Support\Collection;

interface ReplacementRequestRepositoryInterface
{
    /** Every request of a PO, newest first, with the people who acted on it, its items and its files. */
    public function forPurchaseOrder(int $poId): Collection;

    /** Re-reads one request with a row lock (call inside a transaction, after the PO is locked). */
    public function findLocked(int $id): ReplacementRequest;

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): ReplacementRequest;

    /** @param  array<string, mixed>  $attributes */
    public function addItem(ReplacementRequest $request, array $attributes): void;
}
