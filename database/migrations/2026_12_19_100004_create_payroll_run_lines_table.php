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
        Schema::create('payroll_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('employee_no', 20);
            $table->string('last_name');
            $table->string('first_name');
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->string('department_name')->nullable();
            $table->string('pay_basis', 10)->nullable();
            $table->string('pay_frequency', 15)->nullable();
            $table->decimal('rate', 14, 2)->nullable();
            $table->unsignedSmallInteger('factor');
            $table->decimal('daily_rate', 14, 4)->nullable();
            $table->decimal('hourly_rate', 14, 4)->nullable();
            $table->boolean('is_minimum_wage_earner')->default(false);
            $table->unsignedInteger('scheduled_days')->default(0);
            $table->unsignedInteger('days_worked')->default(0);
            $table->unsignedInteger('holidays')->default(0);
            $table->unsignedInteger('missing_out_days')->default(0);
            $table->unsignedInteger('assumed_days')->default(0);
            $table->unsignedInteger('carried_days')->default(0);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('undertime_minutes')->default(0);
            $table->unsignedInteger('overtime_minutes')->default(0);
            $table->decimal('days_absent', 5, 1)->default(0);
            $table->decimal('paid_leave_days', 5, 1)->default(0);
            $table->foreignId('sss_version_id')->nullable()->constrained('statutory_table_versions')->restrictOnDelete();
            $table->foreignId('philhealth_version_id')->nullable()->constrained('statutory_table_versions')->restrictOnDelete();
            $table->foreignId('pagibig_version_id')->nullable()->constrained('statutory_table_versions')->restrictOnDelete();
            $table->foreignId('withholding_version_id')->nullable()->constrained('statutory_table_versions')->restrictOnDelete();
            $table->json('contribution_timings')->nullable();
            $table->decimal('gross_pay', 14, 2)->default(0);
            $table->decimal('taxable_pay', 14, 2)->default(0);
            $table->decimal('employee_shares', 14, 2)->default(0);
            $table->decimal('withholding_tax', 14, 2)->default(0);
            $table->decimal('deductions', 14, 2)->default(0);
            $table->decimal('deferred', 14, 2)->default(0);
            $table->decimal('net_pay', 14, 2)->default(0);
            $table->decimal('employer_shares', 14, 2)->default(0);
            $table->json('warnings');
            $table->json('blockers');
            $table->boolean('is_blocked')->default(false);
            $table->char('fingerprint', 64);
            $table->timestamps();
            $table->unique(['payroll_run_id', 'employee_id'], 'payroll_run_lines_run_employee_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_run_lines');
    }
};
