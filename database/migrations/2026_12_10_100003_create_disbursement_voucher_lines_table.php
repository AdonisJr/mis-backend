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
        Schema::create('disbursement_voucher_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disbursement_voucher_id');
            $table->foreignId('account_id');
            $table->string('description', 255)->nullable();
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->foreign('disbursement_voucher_id', 'dv_lines_voucher_fk')->references('id')->on('disbursement_vouchers')->cascadeOnDelete();
            $table->foreign('account_id', 'dv_lines_account_fk')->references('id')->on('accounts')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('disbursement_voucher_lines');
    }
};
