<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COMPARED_COLUMNS = ['kind', 'code', 'name', 'taxable', 'is_thirteenth_month_basic', 'is_sss_base', 'is_philhealth_base', 'is_pagibig_base', 'is_system'];

    private const BOOLEAN_COLUMNS = ['is_thirteenth_month_basic', 'is_sss_base', 'is_philhealth_base', 'is_pagibig_base', 'is_system'];

    // literal values: this migration must insert and compare the same rows even if the PayItemType constants change later
    private const SEED_ROWS = [
        ['kind' => 'earning', 'code' => 'BASIC', 'name' => 'Basic pay', 'taxable' => 'yes', 'flags' => [true, true, true, true], 'account_code' => '5010', 'is_system' => true],
        ['kind' => 'earning', 'code' => 'OVERTIME', 'name' => 'Overtime', 'taxable' => 'yes', 'flags' => [false, false, false, false], 'account_code' => '5010', 'is_system' => false],
        ['kind' => 'earning', 'code' => 'HOLIDAY_PAY', 'name' => 'Holiday pay', 'taxable' => 'yes', 'flags' => [false, false, false, false], 'account_code' => '5010', 'is_system' => false],
        ['kind' => 'earning', 'code' => 'NIGHT_DIFF', 'name' => 'Night differential', 'taxable' => 'yes', 'flags' => [false, false, false, false], 'account_code' => '5010', 'is_system' => false],
        ['kind' => 'earning', 'code' => 'RICE', 'name' => 'Rice allowance', 'taxable' => 'de_minimis', 'flags' => [false, false, false, false], 'account_code' => '5020', 'is_system' => false],
        ['kind' => 'earning', 'code' => 'CLOTHING', 'name' => 'Clothing allowance', 'taxable' => 'de_minimis', 'flags' => [false, false, false, false], 'account_code' => '5020', 'is_system' => false],
        ['kind' => 'earning', 'code' => 'TRANSPORTATION', 'name' => 'Transportation allowance', 'taxable' => 'yes', 'flags' => [false, false, false, false], 'account_code' => '5020', 'is_system' => false],
        ['kind' => 'earning', 'code' => 'HONORARIUM', 'name' => 'Honorarium', 'taxable' => 'yes', 'flags' => [false, false, false, false], 'account_code' => '5010', 'is_system' => false],
        ['kind' => 'earning', 'code' => 'ADJUSTMENT', 'name' => 'Adjustment', 'taxable' => 'yes', 'flags' => [false, false, false, false], 'account_code' => '5010', 'is_system' => false],
        ['kind' => 'deduction', 'code' => 'ABSENCES', 'name' => 'Absences', 'taxable' => 'yes', 'flags' => [true, true, true, true], 'account_code' => '5010', 'is_system' => true],
        ['kind' => 'deduction', 'code' => 'TARDINESS', 'name' => 'Tardiness / undertime', 'taxable' => 'yes', 'flags' => [true, true, true, true], 'account_code' => '5010', 'is_system' => true],
        ['kind' => 'deduction', 'code' => 'SSS_LOAN', 'name' => 'SSS loan', 'taxable' => 'no', 'flags' => [false, false, false, false], 'account_code' => '2120', 'is_system' => true],
        ['kind' => 'deduction', 'code' => 'PAGIBIG_LOAN', 'name' => 'Pag-IBIG loan', 'taxable' => 'no', 'flags' => [false, false, false, false], 'account_code' => '2120', 'is_system' => true],
        ['kind' => 'deduction', 'code' => 'CASH_ADVANCE', 'name' => 'Cash advance', 'taxable' => 'no', 'flags' => [false, false, false, false], 'account_code' => '1120', 'is_system' => false],
        ['kind' => 'deduction', 'code' => 'OTHER_DEDUCTION', 'name' => 'Other deduction', 'taxable' => 'no', 'flags' => [false, false, false, false], 'account_code' => '1120', 'is_system' => false],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $accountIds = DB::table('accounts')->pluck('id', 'code')->all();
        $takenCodes = DB::table('pay_item_types')->pluck('code')->all();
        $takenNames = DB::table('pay_item_types')->pluck('name')->map(fn (string $name) => mb_strtolower($name))->all();
        $insertedAt = now();

        foreach (self::SEED_ROWS as $seedRow) {
            $isTaken = in_array($seedRow['code'], $takenCodes, true) || in_array(mb_strtolower($seedRow['name']), $takenNames, true);

            if ($isTaken || ! isset($accountIds[$seedRow['account_code']])) {
                continue;
            }

            DB::table('pay_item_types')->insert([...$this->buildColumns($seedRow), 'account_id' => $accountIds[$seedRow['account_code']], 'created_at' => $insertedAt, 'updated_at' => $insertedAt]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::SEED_ROWS as $seedRow) {
            $this->deleteUntouchedSeedRow($seedRow);
        }
    }

    private function deleteUntouchedSeedRow(array $seedRow): void
    {
        $storedRow = DB::table('pay_item_types')->where('code', $seedRow['code'])->first();

        if ($storedRow === null || $this->isReferenced($storedRow->id) || ! $this->isRowUntouched($storedRow, $seedRow)) {
            return;
        }

        DB::table('pay_item_types')->where('id', $storedRow->id)->delete();
    }

    private function isRowUntouched(object $storedRow, array $seedRow): bool
    {
        $accountCode = DB::table('accounts')->where('id', $storedRow->account_id)->value('code');
        $storedValues = array_map(fn (string $column) => in_array($column, self::BOOLEAN_COLUMNS, true) ? (bool) $storedRow->{$column} : $storedRow->{$column}, self::COMPARED_COLUMNS);
        $seedValues = array_values(array_intersect_key($this->buildColumns($seedRow), array_flip(self::COMPARED_COLUMNS)));

        // compared in PHP on cast values: a case-insensitive collation would hide a case-only rename in SQL
        return $accountCode === $seedRow['account_code'] && $storedValues === $seedValues;
    }

    private function isReferenced(int $typeId): bool
    {
        foreach (['employee_recurring_items', 'employee_loans'] as $referencingTable) {
            if (Schema::hasTable($referencingTable) && DB::table($referencingTable)->where('pay_item_type_id', $typeId)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function buildColumns(array $seedRow): array
    {
        [$isThirteenthMonthBasic, $isSssBase, $isPhilhealthBase, $isPagibigBase] = $seedRow['flags'];

        return [
            'kind' => $seedRow['kind'],
            'code' => $seedRow['code'],
            'name' => $seedRow['name'],
            'taxable' => $seedRow['taxable'],
            'is_thirteenth_month_basic' => $isThirteenthMonthBasic,
            'is_sss_base' => $isSssBase,
            'is_philhealth_base' => $isPhilhealthBase,
            'is_pagibig_base' => $isPagibigBase,
            'is_system' => $seedRow['is_system'],
        ];
    }
};
