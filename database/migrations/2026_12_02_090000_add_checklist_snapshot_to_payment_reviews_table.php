<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.1b: the supplier checklist follows the PO's mode of procurement (competitive, small value, emergency). A review
| COPIES the list it started with: { form, label, form_no, revision, effectivity, mode, fallback, items[{key,label,required}] }.
| Nullable: a review made before this step has none, and the rule then works the list out from the PO's mode.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_reviews', function (Blueprint $table) {
            $table->json('checklist_snapshot')->nullable()->after('rule_provisional');
        });
    }

    public function down(): void
    {
        Schema::table('payment_reviews', function (Blueprint $table) {
            $table->dropColumn('checklist_snapshot');
        });
    }
};
