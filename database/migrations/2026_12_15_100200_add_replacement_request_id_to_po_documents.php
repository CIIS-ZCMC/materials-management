<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 8.2a: the Advance Notice Letter of a replacement request is a po_documents row (same private disk, same upload
| service) that carries replacement_request_id, the way termination files carry termination_request_id (8.1b).
| Such a row is NEVER part of the PO Bundle or the combined PDF, and every PO-level action ignores it.
| It shows only on the Replacements tab of the PO page.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('po_documents', function (Blueprint $table) {
            $table->foreignId('replacement_request_id')
                ->nullable()
                ->after('termination_request_id')
                ->constrained('replacement_requests')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('po_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replacement_request_id');
        });
    }
};
