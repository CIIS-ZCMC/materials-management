<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.2b: when a DV was last printed, and when and by whom it was sent to Finance processing.
|   printed_at           set by every print of a DRAFT DV; an edit of the DV clears it (print again before sending)
|   sent_to_finance_at   set by "Send to Finance processing"; stays after a return, so a DV that comes back and is printed
|                        again is listed on the transmittal with the remark RETURN
|   coa_email_pending_at the pending notice "email the DV files and the transmittal to COA" (no email is sent, decision 9;
|                        Phase 11 will read this column)
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disbursement_vouchers', function (Blueprint $table) {
            $table->timestamp('printed_at')->nullable()->after('rule_provisional');
            $table->timestamp('sent_to_finance_at')->nullable()->after('printed_at');
            $table->foreignId('sent_by')->nullable()->after('sent_to_finance_at')->constrained('users')->nullOnDelete();
            $table->timestamp('coa_email_pending_at')->nullable()->after('sent_by');
        });
    }

    public function down(): void
    {
        Schema::table('disbursement_vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_by');
            $table->dropColumn(['printed_at', 'sent_to_finance_at', 'coa_email_pending_at']);
        });
    }
};
