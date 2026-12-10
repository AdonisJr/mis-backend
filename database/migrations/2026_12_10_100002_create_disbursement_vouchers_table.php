<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('disbursement_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_number', 20)->nullable()->unique();
            $table->string('status', 10)->default('draft');
            $table->foreignId('payee_id')->constrained('payees')->restrictOnDelete();
            $table->date('voucher_date')->index();
            $table->string('particulars', 500);
            $table->string('reference_no', 50)->nullable();
            $table->string('payment_method', 15);
            $table->foreignId('source_account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('withholding_tax_amount', 14, 2)->default(0);
            $table->string('atc_code', 10)->nullable();
            $table->string('check_number', 30)->nullable();
            $table->date('check_date')->nullable();
            $table->string('bank_reference', 50)->nullable();
            $table->date('release_date')->nullable();
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'release_date'], 'disbursement_vouchers_status_release_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('disbursement_vouchers');
    }
};
