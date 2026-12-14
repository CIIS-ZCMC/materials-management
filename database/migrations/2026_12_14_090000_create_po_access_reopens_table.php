<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 8.3b (Flow C): the Head of MMS reopens a PO whose access closed after the grace period.
 * One row per reopen. Rows are never changed or deleted, so the history stays. Whether a PO is locked is DERIVED
 * (App\Support\DeliveryRule::graceLockReason), never stored: a reopen only counts while valid_until is today or later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('po_access_reopens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reopened_by')->constrained('users');
            $table->text('reason');
            $table->date('reopened_on');
            $table->date('valid_until');
            // True while the reopen length (mms.delivery.reopen_days) is not confirmed by MMS (PHASE-8-PLAN M8).
            $table->boolean('rule_provisional')->default(true);
            $table->timestamps();

            $table->index(['purchase_order_id', 'valid_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('po_access_reopens');
    }
};
