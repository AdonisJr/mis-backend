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
        Schema::table('payroll_run_lines', function (Blueprint $table) {
            $table->string('payment_method', 10)->nullable();
            $table->foreignId('payroll_payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('paid_on')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payroll_run_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payroll_payment_id');
            $table->dropColumn(['payment_method', 'paid_on']);
        });
    }
};
