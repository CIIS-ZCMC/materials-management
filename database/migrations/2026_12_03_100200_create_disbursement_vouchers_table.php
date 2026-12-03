<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Step 7.2: the DV header (decision 64). One DV pays ONE PO and one or more of its deliveries (the link table is
| dv_deliveries). Payee, PR no. and PO no. are SNAPSHOTS copied when the DV is generated. The amount due and the
| lists of invoice and IAR numbers are DERIVED (gross minus the deduction rows; the deliveries), never stored.
| active_review_id holds the payment review id while the DV is not voided and is NULL after a void: the UNIQUE index
| makes it impossible for one review to have two active DVs (MySQL has no partial unique key).
| tax_snapshot = the tax type, supply type, retention choice and rates used when the DV was generated.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disbursement_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_review_id')->constrained('payment_reviews')->restrictOnDelete();
            $table->unsignedBigInteger('active_review_id')->nullable()->unique();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('dv_number_id')->unique()->constrained('dv_numbers')->restrictOnDelete();
            $table->string('status', 30)->default('draft');

            $table->date('dv_date');
            $table->string('fund_cluster', 50)->nullable();
            $table->string('mode_of_payment', 30)->nullable();
            $table->string('mode_other', 100)->nullable();

            $table->string('payee_name', 255);
            $table->string('payee_address', 500)->nullable();
            $table->string('payee_tin', 50)->nullable();
            $table->string('pr_no', 100)->nullable();
            $table->string('po_no', 100);
            $table->string('ors_burs_no', 100)->nullable();
            $table->string('responsibility_center', 100)->nullable();
            $table->string('mfo_pap', 100)->nullable();
            $table->text('particulars')->nullable();
            $table->string('remarks', 500)->nullable();

            $table->string('tax_type', 20);
            $table->string('supply_type', 40);
            $table->bigInteger('gross_cents');
            $table->json('tax_snapshot')->nullable();

            $table->string('accountant_name', 150)->nullable();
            $table->string('accountant_position', 150)->nullable();
            $table->string('approver_name', 150)->nullable();
            $table->string('approver_position', 150)->nullable();

            $table->boolean('rule_provisional')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('void_reason', 500)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();

            $table->timestamps();

            $table->index('status');
            $table->index('purchase_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disbursement_vouchers');
    }
};
