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
        Schema::create('performance_review_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('performance_review_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('review_template_criterion_id');
            $table->unsignedTinyInteger('score');
            $table->string('comment', 1000)->nullable();
            $table->foreign('review_template_criterion_id', 'pr_scores_criterion_fk')->references('id')->on('review_template_criteria')->restrictOnDelete();
            $table->unique(['performance_review_id', 'review_template_criterion_id'], 'pr_scores_review_criterion_unique');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('performance_review_scores');
    }
};
