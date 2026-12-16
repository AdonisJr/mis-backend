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
        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->string('run_number', 20)->nullable()->unique();
            $table->string('type', 10);
            $table->string('status', 10)->default('draft');
            $table->foreignId('pay_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('pay_date');
            $table->date('month_start');
            $table->date('data_through')->nullable();
            $table->unsignedInteger('employee_count')->default(0);
            $table->decimal('gross_pay', 14, 2)->default(0);
            $table->decimal('employee_shares', 14, 2)->default(0);
            $table->decimal('withholding_tax', 14, 2)->default(0);
            $table->decimal('deductions', 14, 2)->default(0);
            $table->decimal('deferred', 14, 2)->default(0);
            $table->decimal('net_pay', 14, 2)->default(0);
            $table->decimal('employer_shares', 14, 2)->default(0);
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('computed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('computed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'month_start'], 'payroll_runs_status_month_index');
            $table->index(['pay_period_id', 'status'], 'payroll_runs_period_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_runs');
    }
};
