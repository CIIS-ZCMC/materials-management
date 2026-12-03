<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.2: the deduction rows of a DV (withholding tax, VAT, retention, penalty, other). `source` is "suggested"
| (the system worked it out from dv.tax) or "typed" (staff wrote or changed it). Amount due = gross minus the rows (derived).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dv_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disbursement_voucher_id')->constrained('disbursement_vouchers')->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('label', 100);
            $table->bigInteger('amount_cents');
            $table->string('source', 12)->default('typed');
            $table->unsignedInteger('rate_bp')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('disbursement_voucher_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dv_deductions');
    }
};
