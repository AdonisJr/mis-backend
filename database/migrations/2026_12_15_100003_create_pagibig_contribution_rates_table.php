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
        Schema::create('pagibig_contribution_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statutory_table_version_id')->constrained()->cascadeOnDelete();
            $table->decimal('low_salary_ceiling', 14, 2);
            $table->decimal('ee_low_rate_percent', 5, 2);
            $table->decimal('ee_rate_percent', 5, 2);
            $table->decimal('er_rate_percent', 5, 2);
            $table->decimal('max_fund_salary', 14, 2);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pagibig_contribution_rates');
    }
};
