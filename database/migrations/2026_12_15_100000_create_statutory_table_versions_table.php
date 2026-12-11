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
        Schema::create('statutory_table_versions', function (Blueprint $table) {
            $table->id();
            $table->string('agency', 20);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status', 10)->default('draft');
            $table->string('source_circular', 255);
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->index(['agency', 'effective_from'], 'statutory_table_versions_agency_from_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('statutory_table_versions');
    }
};
