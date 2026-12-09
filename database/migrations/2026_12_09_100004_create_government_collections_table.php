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
        Schema::create('government_collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('government_claim_id')->constrained('government_claims')->restrictOnDelete();
            $table->date('collection_date')->index();
            $table->decimal('amount', 14, 2);
            $table->string('reference_no', 50);
            $table->foreignId('bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('remarks', 500)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('government_collections');
    }
};
