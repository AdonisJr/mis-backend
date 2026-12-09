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
        Schema::create('government_collection_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('government_collection_id');
            $table->foreignId('government_claim_line_id');
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->foreign('government_collection_id', 'gov_collection_lines_collection_fk')->references('id')->on('government_collections')->cascadeOnDelete();
            $table->foreign('government_claim_line_id', 'gov_collection_lines_claim_line_fk')->references('id')->on('government_claim_lines')->restrictOnDelete();
            $table->unique(['government_collection_id', 'government_claim_line_id'], 'gov_collection_lines_pair_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('government_collection_lines');
    }
};
