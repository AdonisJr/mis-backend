<?php

namespace Tests\Feature;

use App\Models\LeaveBalance;
use App\Models\LeaveType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTypeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const SEED_MIGRATION = 'database/migrations/2026_12_18_100001_seed_leave_types.php';

    private function loadSeedMigration(): Migration
    {
        return require base_path(self::SEED_MIGRATION);
    }

    public function test_the_nine_statutory_rows_are_seeded_with_their_literal_values(): void
    {
        $expectedByCode = [
            'SIL' => ['Service Incentive Leave', true, true, null, 12, 'yearly', '5.00', null],
            'VL' => ['Vacation Leave', true, true, null, 0, 'none', null, null],
            'SL' => ['Sick Leave', true, true, null, 0, 'none', null, null],
            'ML' => ['Maternity Leave', true, false, 'female', 0, 'none', null, '105.00'],
            'PL' => ['Paternity Leave', true, false, 'male', 0, 'none', null, '7.00'],
            'SPL' => ['Solo Parent Leave', true, false, null, 0, 'none', null, '7.00'],
            'VAWC' => ['VAWC Leave', true, false, 'female', 0, 'none', null, '10.00'],
            'SLW' => ['Special Leave for Women', true, false, 'female', 0, 'none', null, '60.00'],
            'LWOP' => ['Leave Without Pay', false, true, null, 0, 'none', null, null],
        ];

        $this->assertSame(9, LeaveType::count());

        foreach ($expectedByCode as $code => $expected) {
            $leaveType = LeaveType::where('code', $code)->firstOrFail();
            $this->assertSame($expected, [$leaveType->name, $leaveType->is_paid, $leaveType->is_half_day_allowed, $leaveType->eligible_sex, $leaveType->min_service_months, $leaveType->accrual_method, $leaveType->accrual_days, $leaveType->max_days_per_request], $code);
            $this->assertTrue($leaveType->is_statutory && $leaveType->is_active && ! $leaveType->is_carry_over_allowed, $code);
            $this->assertSame([CarbonImmutable::today()->toDateString(), null, null], [$leaveType->accrual_starts_on->toDateString(), $leaveType->accrued_through, $leaveType->eligible_employment_types], $code);
            $this->assertSame($code === 'SPL' || $code === 'VAWC', $leaveType->requires_confirmation, $code);
        }
    }

    public function test_running_the_seed_again_skips_a_row_whose_code_or_name_exists(): void
    {
        LeaveType::where('code', 'VL')->update(['code' => 'vl']);
        LeaveType::where('code', 'SL')->update(['code' => 'SLX']);
        LeaveType::where('code', 'ML')->update(['name' => 'maternity leave']);

        $this->loadSeedMigration()->up();

        $this->assertSame(9, LeaveType::count());
        $this->assertSame([0, 0, 1], [LeaveType::where('code', 'VL')->count(), LeaveType::where('code', 'SL')->count(), LeaveType::where('code', 'ML')->count()]);
    }

    public function test_rolling_back_removes_unused_seeded_rows_and_keeps_one_with_a_balance(): void
    {
        $vl = LeaveType::where('code', 'VL')->first();
        LeaveBalance::factory()->create(['leave_type_id' => $vl->id]);
        $custom = LeaveType::factory()->create();

        $this->loadSeedMigration()->down();

        $this->assertSame([$vl->id, $custom->id], LeaveType::orderBy('id')->pluck('id')->all());
    }
}
