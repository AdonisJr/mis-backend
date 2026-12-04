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
        Schema::create('bank_deposits', function (Blueprint $table) {
            $table->id();
            $table->string('deposit_number', 20)->unique();
            $table->date('deposit_date')->index();
            $table->foreignId('bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('slip_reference', 50);
            $table->decimal('cash_amount', 14, 2)->default(0);
            $table->decimal('check_amount', 14, 2)->default(0);
            $table->decimal('amount', 14, 2);
            $table->string('remarks', 500)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bank_deposits');
    }
};
