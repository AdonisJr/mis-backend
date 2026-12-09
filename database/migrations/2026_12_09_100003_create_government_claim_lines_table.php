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
        Schema::create('government_claim_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('government_claim_id')->constrained('government_claims')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
            $table->foreignId('assessment_id')->constrained('assessments')->restrictOnDelete();
            $table->decimal('claimed_amount', 14, 2);
            $table->string('reference_no', 50)->nullable();
            $table->string('status', 12)->default('open');
            $table->string('disallow_reason', 500)->nullable();
            $table->timestamp('disallowed_at')->nullable();
            $table->foreignId('disallowed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('disallow_undone_at')->nullable();
            $table->foreignId('disallow_undone_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('disallow_undo_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['government_claim_id', 'student_id'], 'government_claim_lines_claim_student_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('government_claim_lines');
    }
};
