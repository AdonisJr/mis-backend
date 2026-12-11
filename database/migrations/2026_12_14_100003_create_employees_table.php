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
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('employee_no', 20)->unique('employees_employee_no_unique');
            $table->string('last_name', 100);
            $table->string('first_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('suffix', 20)->nullable();
            $table->string('sex', 10)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('civil_status', 20)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('contact', 20)->nullable();
            $table->string('personal_email', 150)->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_relationship', 50)->nullable();
            $table->string('emergency_contact_number', 20)->nullable();
            $table->foreignId('user_id')->nullable()->unique('employees_user_id_unique')->constrained()->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('position_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('employment_type', 20)->nullable();
            $table->string('employment_status', 20)->default('active')->index('employees_employment_status_index');
            $table->date('hire_date')->nullable();
            $table->date('regularization_date')->nullable();
            $table->date('separation_date')->nullable();
            $table->string('separation_reason', 500)->nullable();
            $table->text('tin')->nullable();
            $table->text('sss_no')->nullable();
            $table->text('philhealth_no')->nullable();
            $table->text('pagibig_mid')->nullable();
            $table->text('bank_account_no')->nullable();
            $table->boolean('is_substituted_filing')->default(false);
            $table->boolean('is_minimum_wage_earner')->default(false);
            $table->string('pay_basis', 10)->nullable();
            $table->string('payment_method', 10)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
