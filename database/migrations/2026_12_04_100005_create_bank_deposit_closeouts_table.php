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
        Schema::create('bank_deposit_closeouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_deposit_id')->constrained('bank_deposits')->cascadeOnDelete();
            $table->foreignId('cashier_closeout_id')->constrained('cashier_closeouts')->restrictOnDelete();
            $table->decimal('cash_amount', 14, 2)->default(0);
            $table->decimal('check_amount', 14, 2)->default(0);
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->unique(['bank_deposit_id', 'cashier_closeout_id'], 'deposit_closeouts_pair_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bank_deposit_closeouts');
    }
};
