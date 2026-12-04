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
        Schema::create('cashier_closeout_denominations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cashier_closeout_id')->constrained('cashier_closeouts')->cascadeOnDelete();
            $table->string('denomination', 10);
            $table->unsignedInteger('quantity')->default(0);
            $table->timestamps();

            $table->unique(['cashier_closeout_id', 'denomination'], 'closeout_denominations_line_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cashier_closeout_denominations');
    }
};
