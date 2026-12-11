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
        Schema::create('employee_recurring_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('pay_item_type_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('amount_basis', 10);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('cutoff', 10);
            $table->timestamps();
            $table->index(['employee_id', 'start_date'], 'employee_recurring_items_employee_start_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_recurring_items');
    }
};
