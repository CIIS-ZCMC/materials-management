<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.1: which deliveries a payment review covers. active_delivery_id equals delivery_id while the review is OPEN and
| is set to NULL when the review is voided. Its unique key is the database's last line of defence for "a delivery is on
| at most one open review" (MySQL has no partial unique key; NULLs never collide). The Service checks the rule first.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_review_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_review_id')->constrained('payment_reviews')->restrictOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->restrictOnDelete();
            $table->unsignedBigInteger('active_delivery_id')->nullable();
            $table->timestamps();

            $table->unique(['payment_review_id', 'delivery_id']);
            $table->unique('active_delivery_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_review_deliveries');
    }
};
