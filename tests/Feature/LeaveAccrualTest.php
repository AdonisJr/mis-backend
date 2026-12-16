<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use App\Support\LeaveAccrualRunner;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveAccrualTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private const STARTS_ON = '2030-01-01';

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // the seeded rows start accruing on the real migration date, so SIL would otherwise credit 2027 to 2030
        LeaveType::where('is_statutory', true)->update(['is_active' => false]);
        $this->setUpTimekeeping();
        $this->employee = Employee::factory()->create();
    }

    /** @return array{accrued: int, expired: int} */
    private function runAccrual(string $runDate): array
    {
        return (new LeaveAccrualRunner(CarbonImmutable::parse($runDate)))->run();
    }

    private function createMonthlyType(array $fields = []): LeaveType
    {
        return LeaveType::factory()->monthly('1.25')->create(['accrual_starts_on' => self::STARTS_ON, ...$fields]);
    }

    private function countEntries(Employee $employee, LeaveType $leaveType): int
    {
        return LeaveBalanceEntry::whereHas('balance', fn ($query) => $query->where('employee_id', $employee->id)->where('leave_type_id', $leaveType->id))->count();
    }

    /** @return list<string> */
    private function listEntryKeys(LeaveType $leaveType): array
    {
        return LeaveBalanceEntry::whereHas('balance', fn ($query) => $query->where('leave_type_id', $leaveType->id))->orderBy('id')->pluck('entry_key')->all();
    }

    /** @param array<string, mixed> $overrides */
    private function putType(LeaveType $leaveType, array $overrides): void
    {
        $payload = [
            'code' => $leaveType->code, 'name' => $leaveType->name, 'is_paid' => true, 'is_half_day_allowed' => true, 'requires_confirmation' => false,
            'eligible_sex' => null, 'eligible_employment_types' => [], 'min_service_months' => 0, 'accrual_method' => 'monthly', 'accrual_days' => '1.25',
            'accrual_cap_days' => null, 'is_carry_over_allowed' => false, 'carry_over_max_days' => null, 'carry_over_expiry_months' => null, 'max_days_per_request' => null,
            ...$overrides,
        ];

        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveType->id, $payload)->assertOk();
    }

    public function test_a_monthly_type_credits_each_due_date_once_and_a_rerun_adds_nothing(): void
    {
        $leaveType = $this->createMonthlyType();

        $this->assertSame(['accrued' => 9, 'expired' => 0], $this->runAccrual('2030-09-20'));

        $balance = LeaveBalance::where('employee_id', $this->employee->id)->firstOrFail();
        $this->assertSame(['11.25', '2030-09-01', 9], [$balance->accrued, $leaveType->fresh()->accrued_through->toDateString(), $balance->entries()->count()]);
        $this->assertSame('accrual:2030-09', $balance->entries()->reorder('id', 'desc')->value('entry_key'));
        $this->assertSame(['accrued' => 0, 'expired' => 0], $this->runAccrual('2030-09-20'));
        $this->assertSame(9, $balance->entries()->count());
        $this->assertSame(['accrued' => 1, 'expired' => 0], $this->runAccrual('2030-10-01'));
        $this->assertSame(10, $balance->entries()->count());
    }

    public function test_a_yearly_type_credits_once_a_year(): void
    {
        $leaveType = LeaveType::factory()->yearly('5.00')->create(['accrual_starts_on' => self::STARTS_ON]);

        $this->assertSame(1, $this->runAccrual('2030-01-01')['accrued']);
        $this->assertSame(0, $this->runAccrual('2030-09-20')['accrued']);

        $this->assertSame(['accrual:2030'], $this->listEntryKeys($leaveType));
        $this->assertSame('5.00', LeaveBalance::where('leave_type_id', $leaveType->id)->value('accrued'));
    }

    public function test_an_ineligible_or_not_employed_employee_is_skipped_on_that_due_date(): void
    {
        $femaleType = $this->createMonthlyType(['eligible_sex' => 'female']);
        $serviceType = $this->createMonthlyType(['min_service_months' => 12]);
        $plainType = $this->createMonthlyType();
        $lateHire = Employee::factory()->create(['hire_date' => '2030-06-10']);
        $separated = Employee::factory()->create(['hire_date' => '2020-01-15', 'separation_date' => '2030-03-31']);
        $shortService = Employee::factory()->create(['hire_date' => '2029-12-15']);

        $this->runAccrual('2030-09-20');

        $this->assertSame(0, $this->countEntries($this->employee, $femaleType));
        $this->assertSame(0, $this->countEntries($shortService, $serviceType));
        $this->assertSame(9, $this->countEntries($this->employee, $serviceType));
        $this->assertSame(0, $this->countEntries($lateHire, $serviceType));
        $this->assertSame(3, $this->countEntries($lateHire, $plainType));
        $this->assertSame(3, $this->countEntries($separated, $plainType));
    }

    public function test_a_cap_cuts_the_credit_and_the_capped_due_date_is_not_retried(): void
    {
        $leaveType = $this->createMonthlyType(['accrual_cap_days' => '10.00']);

        $this->runAccrual('2030-09-20');

        $balance = LeaveBalance::where('leave_type_id', $leaveType->id)->firstOrFail();
        $this->assertSame(['10.00', 8], [$balance->accrued, $balance->entries()->count()]);
        $this->assertNotContains('accrual:2030-09', $this->listEntryKeys($leaveType));
        $this->assertSame('2030-09-01', $leaveType->fresh()->accrued_through->toDateString());
    }

    public function test_inactive_unpaid_none_confirmation_and_per_request_types_are_skipped(): void
    {
        $skippedTypes = [
            $this->createMonthlyType(['is_active' => false]),
            $this->createMonthlyType(['is_paid' => false]),
            $this->createMonthlyType(['accrual_method' => 'none', 'accrual_days' => null]),
            $this->createMonthlyType(['requires_confirmation' => true]),
            $this->createMonthlyType(['max_days_per_request' => '3.00']),
        ];

        $this->assertSame(['accrued' => 0, 'expired' => 0], $this->runAccrual('2030-09-20'));

        foreach ($skippedTypes as $skippedType) {
            $this->assertNull($skippedType->fresh()->accrued_through);
        }

        $this->assertSame(0, LeaveBalance::count());
    }

    public function test_the_command_runs_the_accrual_validates_the_date_and_is_scheduled(): void
    {
        $this->createMonthlyType();

        $this->artisan('leave:accrue', ['--date' => '2030-13-01'])->expectsOutputToContain('The date must be Y-m-d.')->assertExitCode(1);
        $this->assertSame(0, LeaveBalanceEntry::count());
        $this->artisan('leave:accrue', ['--date' => '2030-09-20'])->expectsOutputToContain('Accrued 9 and expired 0 leave entries.')->assertExitCode(0);
        $this->assertSame(9, LeaveBalanceEntry::count());

        Artisan::call('schedule:list');
        $this->assertStringContainsString('leave:accrue', Artisan::output());
    }

    public function test_a_duplicate_entry_key_on_one_balance_is_rejected_by_the_index(): void
    {
        $balance = LeaveBalance::factory()->create();
        LeaveBalanceEntry::factory()->create(['leave_balance_id' => $balance->id, 'entry_key' => 'accrual:2030-09']);
        LeaveBalanceEntry::factory()->create(['leave_balance_id' => $balance->id, 'entry_key' => null]);
        LeaveBalanceEntry::factory()->create(['leave_balance_id' => $balance->id, 'entry_key' => null]);

        $this->expectException(UniqueConstraintViolationException::class);

        LeaveBalanceEntry::factory()->create(['leave_balance_id' => $balance->id, 'entry_key' => 'accrual:2030-09']);
    }

    public function test_switching_a_yearly_type_to_monthly_credits_only_later_due_dates(): void
    {
        $leaveType = LeaveType::factory()->yearly('5.00')->create(['accrual_starts_on' => self::STARTS_ON]);
        $this->runAccrual('2030-09-20');

        $this->putType($leaveType, ['accrual_method' => 'monthly']);

        $this->assertSame(0, $this->runAccrual('2030-09-20')['accrued']);
        $this->assertSame(1, $this->runAccrual('2030-10-01')['accrued']);
        $this->assertSame(['accrual:2030', 'accrual:2030-10'], $this->listEntryKeys($leaveType));
    }

    public function test_raising_a_cap_never_back_credits_the_capped_due_date(): void
    {
        $leaveType = $this->createMonthlyType(['accrual_cap_days' => '10.00']);
        $this->runAccrual('2030-09-20');

        $this->putType($leaveType, ['accrual_cap_days' => '20.00']);

        $this->assertSame(0, $this->runAccrual('2030-09-20')['accrued']);
        $this->assertSame(1, $this->runAccrual('2030-10-01')['accrued']);
        $balance = LeaveBalance::where('leave_type_id', $leaveType->id)->firstOrFail();
        $this->assertSame(['11.25', 9], [$balance->accrued, $balance->entries()->count()]);
        $this->assertNotContains('accrual:2030-09', $this->listEntryKeys($leaveType));
    }

    public function test_a_changed_employment_type_only_counts_from_the_next_due_date(): void
    {
        $leaveType = $this->createMonthlyType(['eligible_employment_types' => ['regular']]);
        $this->employee->forceFill(['employment_type' => 'contractual'])->save();
        $this->assertSame(0, $this->runAccrual('2030-09-20')['accrued']);

        $this->employee->forceFill(['employment_type' => 'regular'])->save();

        $this->assertSame(0, $this->runAccrual('2030-09-20')['accrued']);
        $this->assertSame(1, $this->runAccrual('2030-10-01')['accrued']);
        $this->assertSame(['accrual:2030-10'], $this->listEntryKeys($leaveType));
    }

    public function test_a_reactivated_type_only_credits_from_the_next_due_date(): void
    {
        $leaveType = $this->createMonthlyType(['is_active' => false]);
        $this->assertSame(0, $this->runAccrual('2030-09-20')['accrued']);

        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveType->id.'/reactivate')->assertOk();

        $this->assertSame(0, $this->runAccrual('2030-09-20')['accrued']);
        $this->assertSame(1, $this->runAccrual('2030-10-01')['accrued']);
        $this->assertSame(['accrual:2030-10'], $this->listEntryKeys($leaveType));
    }

    public function test_a_missed_run_catches_up_across_years(): void
    {
        $leaveType = $this->createMonthlyType(['accrual_starts_on' => '2029-11-01']);

        $this->assertSame(3, $this->runAccrual('2030-01-15')['accrued']);

        $this->assertSame(['accrual:2029-11', 'accrual:2029-12', 'accrual:2030-01'], $this->listEntryKeys($leaveType));
        $this->assertSame(['2.50', '1.25'], LeaveBalance::where('leave_type_id', $leaveType->id)->orderBy('year')->pluck('accrued')->all());
    }
}
