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
        Schema::create('review_template_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_template_section_id')->constrained()->cascadeOnDelete();
            $table->string('description', 500);
            $table->decimal('weight', 5, 2);
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_template_criteria');
    }
};
