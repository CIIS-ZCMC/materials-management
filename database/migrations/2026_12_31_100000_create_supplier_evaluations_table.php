<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Supplier Performance Evaluation (decision 92). One row per supplier and period; points are worked out, not stored. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('status', 10)->default('draft'); // draft | final
            $table->string('series_number', 30)->nullable()->unique();
            $table->json('details'); // header boxes, chosen lines, remarks, recommendations, evaluator
            $table->json('suggested'); // what the records showed when the draft was made
            $table->json('criteria'); // the scoring lines this evaluation uses
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_evaluations');
    }
};
