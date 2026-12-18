<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Step 4.8b-5: the reason of the latest change made after the PO was verified, shown on the checklist itself. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('po_checklist_items', function (Blueprint $table) {
            $table->string('last_reason', 500)->nullable()->after('reviewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('po_checklist_items', function (Blueprint $table) {
            $table->dropColumn('last_reason');
        });
    }
};
