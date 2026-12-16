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
        Schema::table('employee_daily_records', function (Blueprint $table) {
            $table->boolean('is_half_day_leave')->default(false)->after('is_corrected');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employee_daily_records', function (Blueprint $table) {
            $table->dropColumn('is_half_day_leave');
        });
    }
};
