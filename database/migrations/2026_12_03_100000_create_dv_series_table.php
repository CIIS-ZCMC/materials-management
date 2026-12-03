<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.2: one DV number counter per year (decision 64). next_number is where the next SUGGESTION starts;
| only App\Services\DvNumberService writes here.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dv_series', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dv_series');
    }
};
