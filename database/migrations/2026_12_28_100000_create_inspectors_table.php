<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step R.5: the pool of inspectors (hospital order), editable on screen because it changes.
| Deliveries keep their own copy of a name, so changing this list never changes a delivery.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inspectors', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('position')->nullable();
            $table->string('area')->nullable();
            $table->string('groups', 500)->nullable(); // supply groups, separated by ";"
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inspectors');
    }
};
