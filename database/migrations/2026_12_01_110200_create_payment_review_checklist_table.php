<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.1: the reviewer's mark for each supplier-document item (ok, missing or n/a) with an optional note. The label is a
| snapshot of the config label at the time it was marked. An item with no row is "not marked yet".
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_review_checklist', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_review_id')->constrained('payment_reviews')->restrictOnDelete();
            $table->string('item_key', 60);
            $table->string('label', 150);
            $table->string('state', 10);
            $table->string('note', 500)->nullable();
            $table->foreignId('set_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['payment_review_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_review_checklist');
    }
};
