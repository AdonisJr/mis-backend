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
        Schema::create('cashier_closeouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->date('business_date');
            $table->string('status', 10)->default('draft');
            $table->json('expected_snapshot')->nullable();
            $table->decimal('counted_cash_total', 14, 2)->default(0);
            $table->decimal('counted_check_total', 14, 2)->default(0);
            $table->decimal('over_short', 14, 2)->nullable();
            $table->string('remark', 500)->nullable();
            $table->boolean('is_changed_after_close')->default(false);
            $table->decimal('deposited_cash_total', 14, 2)->default(0);
            $table->decimal('deposited_check_total', 14, 2)->default(0);
            $table->decimal('deposited_total', 14, 2)->default(0);
            $table->boolean('is_fully_deposited')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('reopen_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['cashier_id', 'business_date'], 'cashier_closeouts_cashier_date_unique');
            $table->index(['status', 'business_date'], 'cashier_closeouts_status_date_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cashier_closeouts');
    }
};
