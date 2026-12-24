<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('employer_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('registered_name', 150)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('zip_code', 4)->nullable();
            $table->string('tin', 11)->nullable();
            $table->string('branch_code', 5)->nullable();
            $table->string('rdo_code', 4)->nullable();
            $table->string('sss_employer_no', 12)->nullable();
            $table->string('philhealth_pen', 14)->nullable();
            $table->string('pagibig_employer_id', 14)->nullable();
            $table->string('signatory_name', 150)->nullable();
            $table->string('signatory_title', 100)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // the one row the profile routes read and update, so an update never creates a row
        DB::table('employer_profiles')->insert(['created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employer_profiles');
    }
};
