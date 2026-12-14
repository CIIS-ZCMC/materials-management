<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 8.2a (R1, R3): one row = a quantity of ONE delivered row (delivery_items) that must be replaced.
| status is ReplacementStatus (for_replacement | replaced), changed only through StatusTransition::apply().
| R3: this table never changes delivered totals or payment; delivery_items is only READ.
| quantity is DECIMAL(12,3), the same as delivery_items.quantity.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replacement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('replacement_request_id')->constrained('replacement_requests')->restrictOnDelete();
            $table->foreignId('delivery_item_id')->constrained('delivery_items')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->text('remarks')->nullable();
            $table->string('status', 20)->default('for_replacement');
            $table->date('replaced_on')->nullable(); // step 8.2b
            $table->timestamps();

            $table->index(['delivery_item_id', 'status']);
            $table->index(['replacement_request_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replacement_items');
    }
};
