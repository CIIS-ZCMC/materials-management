<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 8.1b (Flow A): the Notice of Termination and the supporting documents of a termination request.
| They are po_documents rows (same private disk, same checks, same upload service) that carry termination_request_id,
| the way delivery files carry delivery_id. A row with termination_request_id is NEVER part of the PO Bundle: it is not
| merged into the combined PDF, not in the page index, and every PO-level action (submit, void, move, remove, "last active
| document") ignores it. It shows only on the Termination tab of the PO page.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('po_documents', function (Blueprint $table) {
            $table->foreignId('termination_request_id')
                ->nullable()
                ->after('delivery_id')
                ->constrained('termination_requests')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('po_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('termination_request_id');
        });
    }
};
