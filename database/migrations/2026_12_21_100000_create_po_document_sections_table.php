<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 4.8d: "what is inside this file". One row = one range of pages of ONE file that holds ONE paper of the Procurement
| checklist (paper_key = a checklist item key, or "other"). The page numbers refer to THAT file. Page numbers in the
| combined PDF are derived (the file's start page + the page - 1) and never stored. The PDF itself is never changed.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('po_document_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('po_document_id')->constrained('po_documents')->cascadeOnDelete();
            $table->string('paper_key', 60);
            $table->unsignedSmallInteger('from_page');
            $table->unsignedSmallInteger('to_page');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['po_document_id', 'from_page']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('po_document_sections');
    }
};
