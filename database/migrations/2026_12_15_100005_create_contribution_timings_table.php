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
        Schema::create('contribution_timings', function (Blueprint $table) {
            $table->id();
            $table->string('contribution', 20)->unique('contribution_timings_contribution_unique');
            $table->string('timing', 10)->default('second');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contribution_timings');
    }
};
