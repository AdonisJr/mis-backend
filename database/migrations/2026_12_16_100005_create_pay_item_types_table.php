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
        Schema::create('pay_item_types', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);
            $table->string('code', 20);
            $table->string('name', 100);
            $table->string('taxable', 10);
            $table->boolean('is_thirteenth_month_basic')->default(false);
            $table->boolean('is_sss_base')->default(false);
            $table->boolean('is_philhealth_base')->default(false);
            $table->boolean('is_pagibig_base')->default(false);
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pay_item_types');
    }
};
