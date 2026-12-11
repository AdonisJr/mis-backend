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
        Schema::create('employee_loan_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_loan_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('source', 20);
            $table->string('reason', 500)->nullable();
            $table->foreignId('pay_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('payroll_reference', 50)->nullable();
            $table->date('paid_on');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_loan_payments');
    }
};
