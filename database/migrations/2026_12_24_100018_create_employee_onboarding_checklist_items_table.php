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
        Schema::create('employee_onboarding_checklist_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('checklist_id');
            $table->string('label', 150);
            $table->string('kind', 20);
            $table->unsignedBigInteger('hr_document_type_id')->nullable();
            $table->unsignedSmallInteger('sort_order');
            $table->boolean('is_done')->default(false);
            $table->date('done_on')->nullable();
            $table->unsignedBigInteger('done_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('checklist_id', 'onb_checklist_items_checklist_fk')->references('id')->on('employee_onboarding_checklists')->cascadeOnDelete();
            $table->foreign('hr_document_type_id', 'onb_checklist_items_doc_type_fk')->references('id')->on('hr_document_types')->nullOnDelete();
            $table->foreign('done_by_user_id', 'onb_checklist_items_done_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_onboarding_checklist_items');
    }
};
