<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 4.8b: the supplier papers checklist of a PO. Procurement's mark (state, note) and the Reviewer's correction
| (review_state, review_note) are both kept; the final state is review_state ?? state and is never stored.
| A later change by Procurement clears the Reviewer's correction but keeps reviewed_by/at ("updated since review").
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('po_checklist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->string('item_key', 60);
            $table->string('label', 200);
            $table->string('state', 10)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('set_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('set_at')->nullable();
            $table->string('review_state', 10)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['purchase_order_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('po_checklist_items');
    }
};
