<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.3a (PHASE-7-PLAN D10, D11): the handover record and the Finance steps of a DV.
|   dv_handovers   one row per handover of the DV package to Finance (a DV that comes back and is sent again has several).
|                  The optional proof (signed copy or photo) lives on the private disk; no status changes with a handover.
|   received_*     Finance confirmed receipt (manual button, the eSignature is not built)
|   check_ada_no .. jev_no, disbursed_*   the payment data of section E of the form, typed by the Cashier
|   returned_*     Finance returned the DV with remarks
| A new "send" clears the received and returned columns; the audit trail keeps the history.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dv_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disbursement_voucher_id')->constrained('disbursement_vouchers')->restrictOnDelete();
            $table->timestamp('handed_at');
            $table->string('received_by_name', 150);
            $table->string('remarks', 500)->nullable();
            $table->string('proof_kind', 10)->nullable();
            $table->string('proof_path', 255)->nullable();
            $table->string('proof_name', 255)->nullable();
            $table->string('proof_mime', 100)->nullable();
            $table->unsignedInteger('proof_size')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index('disbursement_voucher_id');
        });

        Schema::table('disbursement_vouchers', function (Blueprint $table) {
            $table->timestamp('received_by_finance_at')->nullable()->after('coa_email_pending_at');
            $table->foreignId('received_by')->nullable()->after('received_by_finance_at')->constrained('users')->nullOnDelete();
            $table->string('check_ada_no', 100)->nullable()->after('received_by');
            $table->date('payment_date')->nullable()->after('check_ada_no');
            $table->string('bank_name_account', 255)->nullable()->after('payment_date');
            $table->string('or_no', 100)->nullable()->after('bank_name_account');
            $table->date('or_date')->nullable()->after('or_no');
            $table->string('jev_no', 100)->nullable()->after('or_date');
            $table->timestamp('disbursed_at')->nullable()->after('jev_no');
            $table->foreignId('disbursed_by')->nullable()->after('disbursed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable()->after('disbursed_by');
            $table->foreignId('returned_by')->nullable()->after('returned_at')->constrained('users')->nullOnDelete();
            $table->string('return_reason', 500)->nullable()->after('returned_by');
        });
    }

    public function down(): void
    {
        Schema::table('disbursement_vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('disbursed_by');
            $table->dropConstrainedForeignId('returned_by');
            $table->dropColumn(['received_by_finance_at', 'check_ada_no', 'payment_date', 'bank_name_account', 'or_no', 'or_date', 'jev_no', 'disbursed_at', 'returned_at', 'return_reason']);
        });

        Schema::dropIfExists('dv_handovers');
    }
};
