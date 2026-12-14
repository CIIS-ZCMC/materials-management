<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 8.2a (PHASE-8-PLAN R1, R2): Flow B, one row per replacement case on a PO.
| Stages are DERIVED from the dates (ReplacementRule::stage()), never stored. The items carry the stored status.
|   supplier_contacted_on / note   MMS contacted the supplier about the issue (first step of Flow B)
|   advance_notice_requested_*     "Request advance notice" (event only, no email until Phase 11)
|   withdrawn_*                    MMS cancels the request before the supplier retrieves anything (added in 8.2a)
|   pull_out_* .. remarks          filled by step 8.2b (nullable now; the Pull-Out Form fields wait for the sample, M12)
|   inspected_on / inspection_remarks  R5 placeholder, unused while replacement.reinspection_required is false
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replacement_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->text('reason');
            $table->date('supplier_contacted_on');
            $table->text('supplier_contact_note')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();

            $table->timestamp('advance_notice_requested_at')->nullable();
            $table->foreignId('advance_notice_requested_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('withdrawal_reason')->nullable();

            // Step 8.2b
            $table->timestamp('pull_out_completed_at')->nullable();
            $table->foreignId('pull_out_completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('supplier_retrieved_on')->nullable();
            $table->date('received_on')->nullable();
            $table->text('remarks')->nullable();

            // R5 placeholder: re-inspection is NOT part of the flow (replacement.reinspection_required = false).
            $table->date('inspected_on')->nullable();
            $table->text('inspection_remarks')->nullable();

            $table->boolean('rule_provisional')->default(true);
            $table->timestamps();

            $table->index(['purchase_order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replacement_requests');
    }
};
