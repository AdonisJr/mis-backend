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
        Schema::table('disbursement_voucher_lines', function (Blueprint $table) {
            $table->string('remittance_agency', 15)->nullable();
            $table->string('remittance_month', 7)->nullable();
            $table->index(['remittance_agency', 'remittance_month'], 'dv_lines_remittance_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('disbursement_voucher_lines', function (Blueprint $table) {
            $table->dropIndex('dv_lines_remittance_index');
            $table->dropColumn(['remittance_agency', 'remittance_month']);
        });
    }
};
