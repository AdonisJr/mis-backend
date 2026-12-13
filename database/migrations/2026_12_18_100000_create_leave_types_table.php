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
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20);
            $table->string('name', 100);
            $table->boolean('is_paid')->default(true);
            $table->boolean('is_half_day_allowed')->default(false);
            $table->boolean('requires_confirmation')->default(false);
            $table->string('eligible_sex', 6)->nullable();
            $table->json('eligible_employment_types')->nullable();
            $table->unsignedSmallInteger('min_service_months')->default(0);
            $table->string('accrual_method', 10)->default('none');
            $table->decimal('accrual_days', 6, 2)->nullable();
            $table->decimal('accrual_cap_days', 6, 2)->nullable();
            $table->date('accrual_starts_on');
            $table->date('accrued_through')->nullable();
            $table->boolean('is_carry_over_allowed')->default(false);
            $table->decimal('carry_over_max_days', 6, 2)->nullable();
            $table->unsignedTinyInteger('carry_over_expiry_months')->nullable();
            $table->decimal('max_days_per_request', 6, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_statutory')->default(false);
            $table->timestamps();
            $table->unique('code', 'leave_types_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leave_types');
    }
};
