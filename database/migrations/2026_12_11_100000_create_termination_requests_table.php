<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 8.1a (PHASE-8-PLAN T1 to T5): Flow A, the Recommendation to Terminate.
|   One row per request. A PO can have several over time (a disapproved or withdrawn request ends; a new one may follow),
|   but only ONE open request at a time (checked by TerminationRequestService under the PO row lock, tested).
|   The STAGE is derived from the dates (TerminationRule::stage()), never stored. The PO status stays the only stored state.
|   recorded_by        the cancel.initiate person who typed in the end-user's request (the end-user has no login, T4)
|   verified_*         MMS verified the report or supporting information
|   sent_for_approval_* PO verified -> for_termination_approval
|   authority .. decided_*  the approving authority's decision, recorded by a cancel.finalize holder (T3)
|   withdrawn_*        MMS withdrew the request before the decision (added in 8.1a, not in the plan's first list)
|   legal_* .. finalized_*  filled by step 8.1b (nullable now)
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('termination_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->string('origin', 10)->default('manual');
            $table->string('proposed_kind', 12)->nullable();
            $table->string('requester_name', 150);
            $table->string('requester_office', 150)->nullable();
            $table->date('requested_on');
            $table->text('reason');
            $table->text('support_note')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();

            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('verification_note')->nullable();

            $table->timestamp('sent_for_approval_at')->nullable();
            $table->foreignId('sent_for_approval_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('authority', 20)->nullable();
            $table->string('authority_other', 150)->nullable();
            $table->string('decision', 12)->nullable();
            $table->date('decided_on')->nullable();
            $table->string('decision_reference', 150)->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('withdrawal_reason')->nullable();

            // Step 8.1b
            $table->timestamp('legal_requested_at')->nullable();
            $table->foreignId('legal_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('notice_received_on')->nullable();
            $table->string('outcome', 12)->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();

            $table->boolean('rule_provisional')->default(true);
            $table->timestamps();

            $table->index(['purchase_order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('termination_requests');
    }
};
