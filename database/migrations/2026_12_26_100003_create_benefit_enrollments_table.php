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
        Schema::create('benefit_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('benefit_plan_id')->constrained()->restrictOnDelete();
            $table->string('member_no', 50)->nullable();
            $table->date('effective_date');
            $table->date('end_date')->nullable();
            $table->string('status', 10)->default('active');
            $table->timestamps();
            $table->index(['employee_id', 'benefit_plan_id'], 'benefit_enrollments_employee_plan_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('benefit_enrollments');
    }
};
