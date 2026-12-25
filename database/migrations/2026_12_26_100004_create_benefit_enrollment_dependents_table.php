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
        Schema::create('benefit_enrollment_dependents', function (Blueprint $table) {
            $table->id();
            // the generated foreign key names would exceed 63 characters
            $table->foreignId('benefit_enrollment_id')->constrained(indexName: 'benefit_enrollment_dependents_enrollment_foreign')->cascadeOnDelete();
            $table->foreignId('employee_dependent_id')->constrained(indexName: 'benefit_enrollment_dependents_dependent_foreign')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['benefit_enrollment_id', 'employee_dependent_id'], 'benefit_enrollment_dependents_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('benefit_enrollment_dependents');
    }
};
