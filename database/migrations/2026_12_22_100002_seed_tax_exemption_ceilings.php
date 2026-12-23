<?php

use Brick\Math\BigDecimal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // literal values: this migration must insert and compare the same row even if the model constants change later
    private const KEY = 'thirteenth_month_and_other_benefits';

    private const AMOUNT = '90000.00';

    private const EFFECTIVE_FROM = '2018-01-01';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::table('tax_exemption_ceilings')->where('key', self::KEY)->exists()) {
            return;
        }

        $insertedAt = now();

        DB::table('tax_exemption_ceilings')->insert([
            'key' => self::KEY,
            'amount' => self::AMOUNT,
            'effective_from' => self::EFFECTIVE_FROM,
            'created_by' => null,
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $storedRows = DB::table('tax_exemption_ceilings')->where('key', self::KEY)->get();

        if ($storedRows->count() !== 1) {
            return;
        }

        $storedRow = $storedRows->first();
        $isUntouched = BigDecimal::of($storedRow->amount)->isEqualTo(self::AMOUNT) && substr((string) $storedRow->effective_from, 0, 10) === self::EFFECTIVE_FROM;

        if ($isUntouched) {
            DB::table('tax_exemption_ceilings')->where('id', $storedRow->id)->delete();
        }
    }
};
