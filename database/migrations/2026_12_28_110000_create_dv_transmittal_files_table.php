<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Signed IAR Transmittal (decision 90). Rows are only added, never replaced or deleted: a transmittal can gain DVs after it was
| signed, so each file keeps the ids of the DVs that were on the list when it was uploaded.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dv_transmittal_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dv_transmittal_id')->constrained('dv_transmittals')->restrictOnDelete();
            $table->string('path');
            $table->string('name', 200);
            $table->string('mime', 50);
            $table->unsignedBigInteger('size');
            $table->json('voucher_ids');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dv_transmittal_files');
    }
};
