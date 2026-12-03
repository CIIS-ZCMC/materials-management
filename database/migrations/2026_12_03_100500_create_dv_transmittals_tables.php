<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.2 (data only; printing and joining a transmittal come in step 7.2b). PHASE-7-PLAN D3: the IAR Transmittal is a
| DATED LIST of DVs. No number series. A DV returned by Finance and sent again may join a LATER transmittal, so the
| unique index is on (transmittal, DV), not on the DV alone. No unique index on the date, so the `per_dv` mode stays possible.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dv_transmittals', function (Blueprint $table) {
            $table->id();
            $table->date('transmittal_date')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('dv_transmittal_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dv_transmittal_id')->constrained('dv_transmittals')->restrictOnDelete();
            $table->foreignId('disbursement_voucher_id')->constrained('disbursement_vouchers')->restrictOnDelete();
            $table->string('remarks', 200)->nullable();
            $table->timestamps();

            $table->unique(['dv_transmittal_id', 'disbursement_voucher_id'], 'dv_transmittal_items_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dv_transmittal_items');
        Schema::dropIfExists('dv_transmittals');
    }
};
