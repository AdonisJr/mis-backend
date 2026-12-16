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
        Schema::create('payroll_carried_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->foreignId('source_line_id')->constrained('payroll_run_lines')->restrictOnDelete();
            $table->string('pay_basis', 10);
            $table->decimal('daily_rate', 14, 4);
            $table->decimal('hourly_rate', 14, 4);
            $table->decimal('assumed_amount', 14, 2)->default(0);
            $table->foreignId('settled_line_id')->nullable()->constrained('payroll_run_lines')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['employee_id', 'date'], 'payroll_carried_days_employee_date_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_carried_days');
    }
};
