<?php

namespace Tests\Feature;

use App\Http\Controllers\LeaveRequestDecisionController;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Support\LeaveBalanceCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveBalanceCheckTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildFilingPayload(LeaveType $leaveType, string $startDate, string $endDate, array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $leaveType->id, 'start_date' => $startDate, 'end_date' => $endDate, 'reason' => 'Personal', ...$overrides];
    }

    private function findBalance(LeaveType $leaveType, int $year): LeaveBalance
    {
        return LeaveBalance::where('employee_id', $this->employee->id)->where('leave_type_id', $leaveType->id)->where('year', $year)->firstOrFail();
    }

    public function test_a_request_over_the_balance_is_refused_with_the_shortfall_text(): void
    {
        $leaveType = $this->createLeaveType();
        $this->prepareBalance($this->employee, $leaveType)->withAccrued('2.00')->create();

        $this->fileLeave($this->buildFilingPayload($leaveType, '2030-09-23', '2030-09-25'))->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_type_id' => sprintf(LeaveBalanceCheck::SHORTFALL_MESSAGE, '2.00', $leaveType->name, 2030, '3.00')]);
    }

    public function test_pending_requests_reserve_the_balance(): void
    {
        $leaveType = $this->createLeaveType();
        $this->prepareBalance($this->employee, $leaveType)->create();

        $this->fileLeave($this->buildFilingPayload($leaveType, '2030-09-23', '2030-10-02'))->assertCreated()->assertJsonPath('leave_request.days', '8.00');
        $this->fileLeave($this->buildFilingPayload($leaveType, '2030-10-07', '2030-10-09'))->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_type_id' => sprintf(LeaveBalanceCheck::SHORTFALL_MESSAGE, '2.00', $leaveType->name, 2030, '3.00')]);
        $this->fileLeave($this->buildFilingPayload($leaveType, '2030-10-07', '2030-10-08'))->assertCreated();
    }

    public function test_unpaid_leave_needs_no_balance_and_writes_no_entry(): void
    {
        $unpaidType = $this->createLeaveType(['is_paid' => false]);

        $leaveRequestId = $this->fileLeave($this->buildFilingPayload($unpaidType, '2030-09-23', '2030-09-25'))->assertCreated()->json('leave_request.id');
        $this->approveLeave($leaveRequestId)->assertOk()->assertJsonPath('leave_request.status', 'approved');

        $this->assertSame([0, 0], [LeaveBalance::count(), LeaveBalanceEntry::count()]);
    }

    public function test_a_negative_adjustment_after_filing_makes_the_approval_fail_without_a_debit(): void
    {
        $leaveType = $this->createLeaveType();
        $balance = $this->prepareBalance($this->employee, $leaveType)->create();
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload($leaveType, '2030-09-23', '2030-09-25'))->assertCreated()->json('leave_request.id');

        $this->actAsHr()->postJson(self::LEAVE_BALANCES_URL.'/adjustments', ['employee_id' => $this->employee->id, 'leave_type_id' => $leaveType->id, 'year' => 2030, 'amount' => '-9.00', 'reason' => 'Correction'])->assertCreated();

        $this->approveLeave($leaveRequestId)->assertUnprocessable()->assertExactJson(['message' => sprintf(LeaveRequestDecisionController::INSUFFICIENT_MESSAGE, 2030)]);
        $this->assertSame(['0.00', 'pending'], [$balance->fresh()->used, LeaveRequest::find($leaveRequestId)->status]);
        $this->assertDatabaseMissing('leave_balance_entries', ['entry_type' => 'request_debit']);
    }

    public function test_a_year_crossing_request_with_one_short_year_fails_before_any_debit(): void
    {
        $leaveType = LeaveType::factory()->yearly('5.00')->create();
        $this->prepareBalance($this->employee, $leaveType)->create();
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload($leaveType, '2030-12-30', '2031-01-02'))->assertCreated()->json('leave_request.id');

        $leaveType->forceFill(['accrual_days' => '1.00'])->save();

        $this->approveLeave($leaveRequestId)->assertUnprocessable()->assertExactJson(['message' => sprintf(LeaveRequestDecisionController::INSUFFICIENT_MESSAGE, 2031)]);
        $this->assertSame('0.00', $this->findBalance($leaveType, 2030)->used);
        $this->assertSame(0, LeaveBalanceEntry::count());
        $this->assertSame('pending', LeaveRequest::find($leaveRequestId)->status);
    }

    public function test_a_december_request_into_next_year_is_covered_by_the_projected_accrual(): void
    {
        $this->travelToManila('2030-12-10 12:00:00');
        LeaveType::where('is_statutory', true)->update(['is_active' => false]);
        $leaveType = LeaveType::factory()->yearly('5.00')->create(['accrual_starts_on' => '2030-01-01']);
        $this->prepareBalance($this->employee, $leaveType)->create();
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload($leaveType, '2030-12-30', '2031-01-02'))->assertCreated()->json('leave_request.id');

        $this->approveLeave($leaveRequestId)->assertOk()->assertJsonPath('leave_request.days_by_year', ['2030' => '2.00', '2031' => '2.00']);

        $nextYear = $this->findBalance($leaveType, 2031);
        $this->assertSame(['2.00', '2.00', '-2.00'], [$this->findBalance($leaveType, 2030)->used, $nextYear->used, (string) $nextYear->findAvailable()]);

        $this->artisan('leave:accrue', ['--date' => '2031-01-01'])->assertExitCode(0);

        $this->assertSame('3.00', (string) $nextYear->fresh()->findAvailable());
    }

    public function test_a_later_year_is_short_when_the_projected_accrual_does_not_cover_it(): void
    {
        $this->travelToManila('2030-12-10 12:00:00');
        $leaveType = LeaveType::factory()->monthly('1.25')->create();
        $this->prepareBalance($this->employee, $leaveType)->create();

        $this->fileLeave($this->buildFilingPayload($leaveType, '2030-12-30', '2031-01-02'))->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_type_id' => sprintf(LeaveBalanceCheck::SHORTFALL_MESSAGE, '1.25', $leaveType->name, 2031, '2.00')]);
    }
}
