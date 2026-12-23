<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| Step 4.8e: a PO file uploaded as "Guarantee Letter" now counts as a single-paper file of the paper "guarantee_letter".
| This only writes its page mark; the checklist is not ticked here ("Mark the papers found as OK" does that).
*/
return new class extends Migration
{
    public function up(): void
    {
        $files = DB::table('po_documents')
            ->where('type', 'guarantee_letter')
            ->where('status', 'active')
            ->whereNull('delivery_id')->whereNull('termination_request_id')->whereNull('replacement_request_id')
            ->whereNotIn('id', DB::table('po_document_sections')->select('po_document_id'))
            ->get(['id', 'page_count', 'uploaded_by']);

        foreach ($files as $file) {
            DB::table('po_document_sections')->insert([
                'po_document_id' => $file->id,
                'paper_key' => 'guarantee_letter',
                'from_page' => 1,
                'to_page' => max(1, (int) $file->page_count),
                'created_by' => $file->uploaded_by,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the marks are ordinary page marks.
    }
};
