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
        Schema::create('employment_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('contract_type', 20);
            $table->foreignId('position_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date')->nullable()->index('employment_contracts_end_date_index');
            $table->decimal('rate_at_signing', 14, 2);
            $table->string('remarks', 1000)->nullable();
            $table->string('file_path', 255);
            $table->string('file_name', 255);
            $table->string('file_mime', 100);
            $table->unsignedInteger('file_size');
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employment_contracts');
    }
};
