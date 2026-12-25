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
        Schema::create('employee_onboarding_checklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete()->unique('employee_onboarding_checklists_employee_unique');
            $table->unsignedBigInteger('template_id')->nullable();
            $table->string('template_name', 100);
            $table->timestamps();

            $table->foreign('template_id', 'onb_checklists_template_fk')->references('id')->on('onboarding_checklist_templates')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_onboarding_checklists');
    }
};
