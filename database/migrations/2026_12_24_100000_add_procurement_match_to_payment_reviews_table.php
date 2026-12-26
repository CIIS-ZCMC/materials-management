<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 4.8f: what the DV Team said about the papers against the Procurement checklist:
| { matched, exceptions: {paper_key: note}, by, at }. Nullable: nothing confirmed yet.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_reviews', function (Blueprint $table) {
            $table->json('procurement_match')->nullable()->after('checklist_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('payment_reviews', function (Blueprint $table) {
            $table->dropColumn('procurement_match');
        });
    }
};
