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
        Schema::create('benefit_plans', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('provider', 150);
            $table->string('name', 150);
            $table->string('coverage_period', 100)->nullable();
            $table->json('eligible_employment_types');
            $table->unsignedSmallInteger('min_service_months')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('benefit_plans');
    }
};
