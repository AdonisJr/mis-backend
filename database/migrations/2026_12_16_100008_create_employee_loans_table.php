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
        Schema::create('employee_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('pay_item_type_id')->constrained()->restrictOnDelete();
            $table->decimal('principal', 14, 2);
            $table->decimal('amortization', 14, 2);
            $table->decimal('balance', 14, 2);
            $table->date('start_date');
            $table->string('status', 10)->default('active');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'status'], 'employee_loans_employee_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_loans');
    }
};
