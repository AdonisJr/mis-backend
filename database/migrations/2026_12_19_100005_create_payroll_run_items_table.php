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
        Schema::create('payroll_run_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_line_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 15);
            $table->string('source', 15);
            $table->string('code', 20);
            $table->string('name', 100);
            $table->foreignId('pay_item_type_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('taxable', 10)->nullable();
            $table->boolean('is_thirteenth_month_basic')->default(false);
            $table->boolean('is_sss_base')->default(false);
            $table->boolean('is_philhealth_base')->default(false);
            $table->boolean('is_pagibig_base')->default(false);
            $table->decimal('quantity', 10, 2)->nullable();
            $table->string('unit', 10)->nullable();
            $table->decimal('rate', 14, 4)->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->decimal('deferred_amount', 14, 2)->default(0);
            $table->foreignId('employee_recurring_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('statutory_table_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('remarks', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_run_items');
    }
};
