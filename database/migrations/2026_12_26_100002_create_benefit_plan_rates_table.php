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
        Schema::create('benefit_plan_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('benefit_plan_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from');
            $table->decimal('member_premium', 14, 2);
            $table->decimal('dependent_premium', 14, 2);
            $table->decimal('employer_share_percent', 5, 2);
            $table->decimal('employee_share_percent', 5, 2);
            $table->timestamps();
            $table->unique(['benefit_plan_id', 'effective_from'], 'benefit_plan_rates_plan_effective_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('benefit_plan_rates');
    }
};
