<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.1: the payment review header (one PO, a chosen set of its deliveries). The override columns hold the
| MMS Head's CURRENT override: the history of every override is in the audit log (dv_override_recorded).
| override_snapshot = { check key: { label, subjects[], reason } } of the waivable failures that were waived.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->string('status', 20)->default('open');
            $table->boolean('rule_provisional')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();

            $table->text('override_reason')->nullable();
            $table->foreignId('override_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('override_at')->nullable();
            $table->json('override_snapshot')->nullable();

            $table->string('void_reason', 500)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();

            $table->timestamps();

            $table->index('status');
            $table->index('purchase_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reviews');
    }
};
