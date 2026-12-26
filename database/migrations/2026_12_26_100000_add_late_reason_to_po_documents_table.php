<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 4.8j part 1: why a paper was added after the PO was verified. Empty for every other file. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('po_documents', function (Blueprint $table): void {
            $table->string('late_reason', 500)->nullable()->after('void_reason');
        });
    }

    public function down(): void
    {
        Schema::table('po_documents', function (Blueprint $table): void {
            $table->dropColumn('late_reason');
        });
    }
};
