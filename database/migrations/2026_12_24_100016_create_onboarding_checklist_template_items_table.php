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
        Schema::create('onboarding_checklist_template_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('template_id');
            $table->string('label', 150);
            $table->string('kind', 20);
            $table->unsignedBigInteger('hr_document_type_id')->nullable();
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();

            $table->foreign('template_id', 'onb_template_items_template_fk')->references('id')->on('onboarding_checklist_templates')->cascadeOnDelete();
            $table->foreign('hr_document_type_id', 'onb_template_items_doc_type_fk')->references('id')->on('hr_document_types')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('onboarding_checklist_template_items');
    }
};
