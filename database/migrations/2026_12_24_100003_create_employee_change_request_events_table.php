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
        Schema::create('employee_change_request_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_change_request_id');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('action', 10);
            $table->string('from_status', 10)->nullable();
            $table->string('to_status', 10);
            $table->json('payload');
            $table->timestamps();
            $table->foreign('employee_change_request_id', 'ecr_events_request_fk')->references('id')->on('employee_change_requests')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_change_request_events');
    }
};
