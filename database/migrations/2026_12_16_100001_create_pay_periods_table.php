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
        Schema::create('pay_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_schedule_id')->constrained()->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->date('pay_date');
            $table->unsignedTinyInteger('cutoff_index');
            $table->string('status', 15)->default('open');
            $table->timestamps();
            $table->unique(['pay_schedule_id', 'start_date'], 'pay_periods_schedule_start_unique');
            $table->index(['pay_schedule_id', 'end_date'], 'pay_periods_schedule_end_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pay_periods');
    }
};
