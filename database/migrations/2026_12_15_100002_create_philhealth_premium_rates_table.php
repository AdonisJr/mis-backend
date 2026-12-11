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
        Schema::create('philhealth_premium_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statutory_table_version_id')->constrained()->cascadeOnDelete();
            $table->decimal('rate_percent', 5, 2);
            $table->decimal('income_floor', 14, 2);
            $table->decimal('income_ceiling', 14, 2);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('philhealth_premium_rates');
    }
};
