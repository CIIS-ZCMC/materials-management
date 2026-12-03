<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.2: every DV number ever handed out. Never deleted: a voided number stays here, so it is never used again.
| The unique index on `number` (and on series + sequence) is the last line of defence against a duplicate.
| disbursement_voucher_id has no foreign key on purpose (the number is reserved a moment before its DV row exists).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dv_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('dv_series_id')->constrained('dv_series')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('status', 10)->default('used');
            $table->unsignedBigInteger('disbursement_voucher_id')->nullable()->index();
            $table->foreignId('reserved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reserved_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->unique(['dv_series_id', 'sequence']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dv_numbers');
    }
};
