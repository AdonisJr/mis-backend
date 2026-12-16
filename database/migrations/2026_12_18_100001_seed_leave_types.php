<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // literal values: this migration must insert and remove the same rows even if the LeaveType constants change later
    private const RULE_DEFAULTS = [
        'is_paid' => true,
        'is_half_day_allowed' => false,
        'requires_confirmation' => false,
        'eligible_sex' => null,
        'eligible_employment_types' => null,
        'min_service_months' => 0,
        'accrual_method' => 'none',
        'accrual_days' => null,
        'accrual_cap_days' => null,
        'is_carry_over_allowed' => false,
        'carry_over_max_days' => null,
        'carry_over_expiry_months' => null,
        'max_days_per_request' => null,
        'is_active' => true,
        'is_statutory' => true,
    ];

    private const SEED_ROWS = [
        ['code' => 'SIL', 'name' => 'Service Incentive Leave', 'is_paid' => true, 'is_half_day_allowed' => true, 'requires_confirmation' => false, 'eligible_sex' => null, 'eligible_employment_types' => null, 'min_service_months' => 12, 'accrual_method' => 'yearly', 'accrual_days' => '5.00', 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => null],
        ['code' => 'VL', 'name' => 'Vacation Leave', 'is_paid' => true, 'is_half_day_allowed' => true, 'requires_confirmation' => false, 'eligible_sex' => null, 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => null],
        ['code' => 'SL', 'name' => 'Sick Leave', 'is_paid' => true, 'is_half_day_allowed' => true, 'requires_confirmation' => false, 'eligible_sex' => null, 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => null],
        ['code' => 'ML', 'name' => 'Maternity Leave', 'is_paid' => true, 'is_half_day_allowed' => false, 'requires_confirmation' => false, 'eligible_sex' => 'female', 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => '105.00'],
        ['code' => 'PL', 'name' => 'Paternity Leave', 'is_paid' => true, 'is_half_day_allowed' => false, 'requires_confirmation' => false, 'eligible_sex' => 'male', 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => '7.00'],
        ['code' => 'SPL', 'name' => 'Solo Parent Leave', 'is_paid' => true, 'is_half_day_allowed' => false, 'requires_confirmation' => true, 'eligible_sex' => null, 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => '7.00'],
        ['code' => 'VAWC', 'name' => 'VAWC Leave', 'is_paid' => true, 'is_half_day_allowed' => false, 'requires_confirmation' => true, 'eligible_sex' => 'female', 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => '10.00'],
        ['code' => 'SLW', 'name' => 'Special Leave for Women', 'is_paid' => true, 'is_half_day_allowed' => false, 'requires_confirmation' => false, 'eligible_sex' => 'female', 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => '60.00'],
        ['code' => 'LWOP', 'name' => 'Leave Without Pay', 'is_paid' => false, 'is_half_day_allowed' => true, 'requires_confirmation' => false, 'eligible_sex' => null, 'eligible_employment_types' => null, 'min_service_months' => 0, 'accrual_method' => 'none', 'accrual_days' => null, 'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => null],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $insertedAt = now();

        foreach (self::SEED_ROWS as $seedRow) {
            if ($this->isTaken($seedRow)) {
                continue;
            }

            DB::table('leave_types')->insert([
                ...self::RULE_DEFAULTS,
                ...$seedRow,
                'accrual_starts_on' => $insertedAt->toDateString(),
                'accrued_through' => null,
                'created_at' => $insertedAt,
                'updated_at' => $insertedAt,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::SEED_ROWS as $seedRow) {
            $this->deleteIfUnused($seedRow['code']);
        }
    }

    /** @param array<string, mixed> $seedRow */
    private function isTaken(array $seedRow): bool
    {
        return DB::table('leave_types')
            ->where(fn ($query) => $query->whereRaw('LOWER(code) = LOWER(?)', [$seedRow['code']])->orWhereRaw('LOWER(name) = LOWER(?)', [$seedRow['name']]))
            ->exists();
    }

    // a full rollback drops the balance and request tables first, so a missing table means there are no rows
    private function deleteIfUnused(string $code): void
    {
        $leaveTypeId = DB::table('leave_types')->where('code', $code)->where('is_statutory', true)->value('id');

        if ($leaveTypeId === null || $this->hasRows('leave_balances', $leaveTypeId) || $this->hasRows('leave_requests', $leaveTypeId)) {
            return;
        }

        DB::table('leave_types')->where('id', $leaveTypeId)->delete();
    }

    private function hasRows(string $table, int $leaveTypeId): bool
    {
        return Schema::hasTable($table) && DB::table($table)->where('leave_type_id', $leaveTypeId)->exists();
    }
};
