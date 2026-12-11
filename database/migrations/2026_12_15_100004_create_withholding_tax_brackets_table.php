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
        Schema::create('withholding_tax_brackets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statutory_table_version_id')->constrained()->cascadeOnDelete();
            $table->string('frequency', 15);
            $table->decimal('range_from', 14, 2);
            $table->decimal('range_to', 14, 2)->nullable();
            $table->decimal('base_tax', 14, 2);
            $table->decimal('rate_percent', 5, 2);
            $table->decimal('excess_over', 14, 2);
            $table->timestamps();
            $table->index(['statutory_table_version_id', 'frequency'], 'withholding_tax_brackets_version_frequency_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('withholding_tax_brackets');
    }
};
