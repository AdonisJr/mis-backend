<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\AdjustLeaveBalanceRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveBalanceTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private const ADJUSTMENTS_URL = self::LEAVE_BALANCES_URL.'/adjustments';

    private Employee $employee;

    private LeaveType $leaveType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee(['last_name' => 'Alpha', 'first_name' => 'Ana']);
        $this->leaveType = $this->createLeaveType(['code' => 'FLT100', 'name' => 'Factory Leave 100']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildAdjustmentPayload(array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'year' => 2030, 'amount' => '2.50', 'reason' => 'Opening balance', ...$overrides];
    }

    public function test_the_list_returns_employees_with_their_balances_pending_days_and_filters(): void
    {
        $department = Department::factory()->create();
        $second = $this->createScheduledEmployee(['last_name' => 'Bravo', 'first_name' => 'Ben', 'department_id' => $department->id]);
        $otherType = $this->createLeaveType(['code' => 'FLT099', 'name' => 'Factory Leave 099']);
        $balance = $this->prepareBalance($this->employee, $this->leaveType)->create();
        $this->prepareBalance($this->employee, $otherType)->create();
        $this->prepareBalance($second, $this->leaveType)->create(['year' => 2031]);
        LeaveRequest::factory()->create(['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'days_by_year' => [2030 => '1.50'], 'days' => '1.50']);

        $listResponse = $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL)->assertOk();

        $this->assertSame(['year', 'employees', 'meta'], array_keys($listResponse->json()));
        $this->assertSame(2030, $listResponse->json('year'));
        $this->assertSame(['Alpha', 'Bravo'], array_column(array_column($listResponse->json('employees'), 'employee'), 'last_name'));
        $this->assertSame(['employee', 'balances'], array_keys($listResponse->json('employees.0')));
        $this->assertSame(self::EMPLOYEE_REF_KEYS, array_keys($listResponse->json('employees.0.employee')));
        $this->assertSame(self::BALANCE_KEYS, array_keys($listResponse->json('employees.0.balances.0')));
        $this->assertSame(['FLT099', 'FLT100'], array_column(array_column($listResponse->json('employees.0.balances'), 'leave_type'), 'code'));
        $this->assertSame(['1.50', '10.00', '10.00'], [$listResponse->json('employees.0.balances.1.pending'), $listResponse->json('employees.0.balances.1.accrued'), $listResponse->json('employees.0.balances.1.available')]);
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
        $this->assertSame([], $listResponse->json('employees.1.balances'));
        $this->assertCount(1, $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'?employee_id='.$second->id)->json('employees'));
        $this->assertCount(1, $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'?department_id='.$department->id)->json('employees'));
        $this->assertCount(1, $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'?search=alpha')->json('employees'));
        $this->assertCount(1, $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'?leave_type_id='.$otherType->id)->json('employees.0.balances'));
        $this->assertSame([2031, 1], [$this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'?year=2031&employee_id='.$second->id)->json('year'), count($this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'?year=2031&employee_id='.$second->id)->json('employees.0.balances'))]);
        $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'?year=1999')->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->assertSame($balance->id, $listResponse->json('employees.0.balances.1.id'));
    }

    public function test_one_employees_balances_are_listed_by_year_and_an_unknown_employee_is_404(): void
    {
        $this->prepareBalance($this->employee, $this->leaveType)->create();
        $this->prepareBalance($this->employee, $this->leaveType)->create(['year' => 2031]);
        $employeeUrl = self::HR_EMPLOYEES_URL.'/'.$this->employee->id.'/leave-balances';

        $balanceResponse = $this->actAsHr()->getJson($employeeUrl.'?year=2031')->assertOk();

        $this->assertSame(['employee', 'year', 'balances'], array_keys($balanceResponse->json()));
        $this->assertSame(2031, $balanceResponse->json('year'));
        $this->assertCount(1, $balanceResponse->json('balances'));
        $this->assertSame(2030, $this->actAsHr()->getJson($employeeUrl)->json('year'));
        $this->actAsHr()->getJson($employeeUrl.'?year=2101')->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->actAsHr()->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/leave-balances')->assertNotFound();
    }

    public function test_a_balance_detail_shows_its_ledger_and_an_unknown_id_is_404(): void
    {
        $balance = $this->prepareBalance($this->employee, $this->leaveType)->create();
        $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload())->assertCreated();

        $detailResponse = $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'/'.$balance->id)->assertOk();

        $this->assertSame(['leave_balance'], array_keys($detailResponse->json()));
        $this->assertSame(self::BALANCE_DETAIL_KEYS, array_keys($detailResponse->json('leave_balance')));
        $this->assertSame(self::ENTRY_KEYS, array_keys($detailResponse->json('leave_balance.entries.0')));
        $this->assertSame(self::EMPLOYEE_REF_KEYS, array_keys($detailResponse->json('leave_balance.employee')));
        $this->assertSame(['adjustment', '2.50', 'Opening balance', '12.50'], [
            $detailResponse->json('leave_balance.entries.0.entry_type'), $detailResponse->json('leave_balance.entries.0.amount'),
            $detailResponse->json('leave_balance.entries.0.reason'), $detailResponse->json('leave_balance.available'),
        ]);
        $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_an_adjustment_is_posted_and_may_leave_the_balance_below_its_pending_days(): void
    {
        $this->prepareBalance($this->employee, $this->leaveType)->create();

        $addResponse = $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload())->assertCreated();

        $this->assertSame(self::BALANCE_DETAIL_KEYS, array_keys($addResponse->json('leave_balance')));
        $this->assertSame(['2.50', '12.50', 'Opening balance'], [$addResponse->json('leave_balance.adjusted'), $addResponse->json('leave_balance.available'), $addResponse->json('leave_balance.entries.0.reason')]);
        $this->assertSame(['id', 'name'], array_keys($addResponse->json('leave_balance.entries.0.actor')));

        LeaveRequest::factory()->create(['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'days_by_year' => [2030 => '3.00'], 'days' => '3.00']);
        $cutResponse = $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload(['amount' => '-10.50']))->assertCreated();

        $this->assertSame(['2.00', '3.00'], [$cutResponse->json('leave_balance.available'), $cutResponse->json('leave_balance.pending')]);
    }

    public function test_an_adjustment_cannot_make_the_balance_negative(): void
    {
        $this->prepareBalance($this->employee, $this->leaveType)->create();

        $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload(['amount' => '-10.01']))->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => AdjustLeaveBalanceRequest::NEGATIVE_MESSAGE]);
        $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload(['year' => 2035, 'amount' => '-0.50']))->assertUnprocessable()->assertJsonValidationErrors(['amount']);
        $this->assertSame(0, LeaveBalanceEntry::count());
        $this->assertSame(1, LeaveBalance::count());
    }

    public function test_unpaid_and_per_occurrence_types_have_no_balance_to_adjust(): void
    {
        foreach (['LWOP', 'ML'] as $statutoryCode) {
            $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload(['leave_type_id' => LeaveType::where('code', $statutoryCode)->value('id')]))
                ->assertUnprocessable()->assertJsonValidationErrors(['leave_type_id' => AdjustLeaveBalanceRequest::NO_BALANCE_MESSAGE]);
        }

        $this->assertSame(0, LeaveBalance::count());
    }

    public function test_an_adjustment_rejects_invalid_fields_on_the_exact_key(): void
    {
        $invalidPayloads = [
            ['amount', ['amount' => '0']],
            ['amount', ['amount' => '0.00']],
            ['amount', ['amount' => '1.005']],
            ['amount', ['amount' => '367']],
            ['amount', ['amount' => '-367']],
            ['amount', ['amount' => null]],
            ['reason', ['reason' => '']],
            ['reason', ['reason' => str_repeat('A', 501)]],
            ['year', ['year' => '1999']],
            ['year', ['year' => '2101']],
            ['employee_id', ['employee_id' => self::MISSING_ID]],
            ['leave_type_id', ['leave_type_id' => self::MISSING_ID]],
        ];

        foreach ($invalidPayloads as [$errorKey, $overrides]) {
            $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->actAsHr()->postJson(self::ADJUSTMENTS_URL, $this->buildAdjustmentPayload(['amount' => '0']))->assertJsonValidationErrors(['amount' => AdjustLeaveBalanceRequest::ZERO_AMOUNT_MESSAGE]);
    }

    public function test_an_employee_with_only_an_empty_balance_row_can_be_deleted_but_one_with_a_ledger_amount_cannot(): void
    {
        $emptyEmployee = Employee::factory()->create();
        $emptyBalance = $this->prepareBalance($emptyEmployee, $this->leaveType)->create(['accrued' => '0.00']);
        $ledgerEmployee = Employee::factory()->create();
        $ledgerBalance = $this->prepareBalance($ledgerEmployee, $this->leaveType)->create();
        LeaveBalanceEntry::factory()->create(['leave_balance_id' => $ledgerBalance->id]);
        LeaveBalanceEntry::factory()->create(['leave_balance_id' => $emptyBalance->id, 'entry_type' => 'carry_out', 'entry_key' => 'carry_out', 'amount' => '0.00']);

        $this->actAsHr()->deleteJson(self::HR_EMPLOYEES_URL.'/'.$ledgerEmployee->id)->assertUnprocessable()->assertExactJson(['message' => HrEmployeeController::HAS_HISTORY_MESSAGE]);
        $this->actAsHr()->deleteJson(self::HR_EMPLOYEES_URL.'/'.$emptyEmployee->id)->assertNoContent();

        $this->assertDatabaseMissing('leave_balances', ['id' => $emptyBalance->id]);
        $this->assertDatabaseMissing('leave_balance_entries', ['leave_balance_id' => $emptyBalance->id]);
        $this->assertDatabaseHas('leave_balances', ['id' => $ledgerBalance->id]);
    }
}
