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
        Schema::create('sss_contribution_brackets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statutory_table_version_id')->constrained()->cascadeOnDelete();
            $table->decimal('range_from', 14, 2);
            $table->decimal('range_to', 14, 2)->nullable();
            $table->decimal('msc', 14, 2);
            $table->decimal('ee_share', 14, 2);
            $table->decimal('er_share', 14, 2);
            $table->decimal('ec', 14, 2);
            $table->decimal('mpf_ee', 14, 2);
            $table->decimal('mpf_er', 14, 2);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sss_contribution_brackets');
    }
};
