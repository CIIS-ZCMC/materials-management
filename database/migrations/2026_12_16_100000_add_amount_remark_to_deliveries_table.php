<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 6.4: the PO Reviewer's remark on the amount of a delivery. One nullable text column and nothing else.
| It is written ONLY by DeliveryItemService::record(), when the Reviewer says "these are all the items of this IAR" and the
| value of the delivered items still differs from the typed Amount (the invoice figure) beyond the tolerance.
| The Amount itself (amount_cents) is never changed by it, and the Encoder's form does not have this field.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->text('amount_remark')->nullable()->after('amount_cents');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn('amount_remark');
        });
    }
};
