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
        Schema::create('tax_annualizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->foreignId('payroll_run_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_run_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('withholding_version_id')->constrained('statutory_table_versions')->restrictOnDelete();
            $table->decimal('present_taxable_compensation', 14, 2);
            $table->decimal('present_tax_withheld', 14, 2);
            $table->decimal('previous_taxable_compensation', 14, 2);
            $table->decimal('previous_tax_withheld', 14, 2);
            $table->decimal('annual_taxable_compensation', 14, 2);
            $table->decimal('annual_tax_due', 14, 2);
            $table->decimal('total_tax_withheld', 14, 2);
            $table->decimal('additional_tax', 14, 2);
            $table->decimal('tax_refund', 14, 2);
            $table->timestamps();
            $table->unique(['employee_id', 'year'], 'tax_annualizations_employee_year_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tax_annualizations');
    }
};
