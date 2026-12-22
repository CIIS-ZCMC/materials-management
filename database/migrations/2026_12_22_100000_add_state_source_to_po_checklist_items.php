<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Step 4.8e: where a checklist mark came from ('pages' = from page marks, null = a person saved it).
| Also moves a PO that picked the removed Small Value Rev 2 form to Rev 3.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('po_checklist_items', function (Blueprint $table) {
            $table->string('state_source', 10)->nullable()->after('last_reason');
        });

        DB::table('purchase_orders')->where('procurement_form', 'small_value_r2')->update(['procurement_form' => 'small_value_r3']);
    }

    public function down(): void
    {
        Schema::table('po_checklist_items', function (Blueprint $table) {
            $table->dropColumn('state_source');
        });
    }
};
