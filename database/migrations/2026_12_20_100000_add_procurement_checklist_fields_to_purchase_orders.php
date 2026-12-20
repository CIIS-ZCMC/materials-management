<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 4.8c: the Procurement checklist.
|   procurement_form    a form key of config mms.procurement_checklists that a person picked on the PO; null = automatic
|                       (by mode of procurement and PO date). Not mass-assignable: only PoChecklistService writes it.
|   checklist_remarks   the one free-text "Remarks" box of the paper form.
| Existing rows stay null. No data is copied (the saved checklist marks are demo data; keys that no form lists are kept
| in po_checklist_items and are simply not shown).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('procurement_form', 40)->nullable()->after('mode_of_procurement');
            $table->text('checklist_remarks')->nullable()->after('procurement_form');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn(['procurement_form', 'checklist_remarks']);
        });
    }
};
