<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.2: the deliveries a DV pays. active_delivery_id holds the delivery id while the DV is not voided and is NULL
| after a void; its UNIQUE index means a delivery is on at most one ACTIVE DV (the same trick as decision 62).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dv_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disbursement_voucher_id')->constrained('disbursement_vouchers')->restrictOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->restrictOnDelete();
            $table->unsignedBigInteger('active_delivery_id')->nullable()->unique();
            $table->timestamps();

            $table->unique(['disbursement_voucher_id', 'delivery_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dv_deliveries');
    }
};
