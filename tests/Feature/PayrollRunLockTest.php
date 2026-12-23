<?php

namespace Tests\Feature;

use App\Http\Controllers\StatutoryTableController;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\StatutoryTableVersion;
use App\Models\TimeCorrection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunLockTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    private const RECURRING_ITEMS_URL = self::HR_URL.'/recurring-items';

    private const LOANS_URL = self::HR_URL.'/loans';

    private const STATUTORY_TABLES_URL = self::HR_URL.'/statutory-tables';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return array{Employee, EmployeeRecurringItem} an employee with a cash advance of 200 a period, in a run of the first fortnight */
    private function createEmployeeWithRecurringItem(bool $isApproved): array
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $item = EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('CASH_ADVANCE')->id, 'amount' => '200.00', 'start_date' => '2020-01-01']);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->computePeriod($this->createPeriod());

        if ($isApproved) {
            $this->approveRun($run);
        }

        return [$employee, $item];
    }

    /** @return array<string, mixed> */
    private function buildItemPayload(EmployeeRecurringItem $item, array $overrides = []): array
    {
        return [
            'pay_item_type_id' => $item->pay_item_type_id,
            'amount' => $item->amount,
            'amount_basis' => $item->amount_basis,
            'start_date' => $item->start_date->toDateString(),
            'end_date' => null,
            'cutoff' => $item->cutoff,
            ...$overrides,
        ];
    }

    /** @param array<string, string> $overrides */
    private function copySeededVersion(array $overrides = []): TestResponse
    {
        $seeded = StatutoryTableVersion::where('agency', StatutoryTableVersion::AGENCY_SSS)->orderBy('id')->firstOrFail();

        return $this->actAsAdmin()->postJson(self::STATUTORY_TABLES_URL, [
            'copy_from_version_id' => $seeded->id,
            'effective_from' => '2027-01-01',
            'effective_to' => '2027-12-31',
            'source_circular' => 'Test circular',
            ...$overrides,
        ]);
    }

    // pending requests filed for a date of the first fortnight, before the run is approved
    private function createPendingRequests(Employee $employee): array
    {
        return [
            'correction' => TimeCorrection::factory()->create(['employee_id' => $employee->id, 'date' => '2030-09-04']),
            'overtime' => OvertimeRequest::factory()->create(['employee_id' => $employee->id, 'date' => '2030-09-04', 'hours' => '2.00']),
            'leave' => LeaveRequest::factory()->create(['employee_id' => $employee->id, 'start_date' => '2030-09-04', 'end_date' => '2030-09-04']),
        ];
    }

    // pending requests filed for a date of the first fortnight, then the run of that fortnight approved
    private function approveFortnightWithPendingRequests(): array
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $pending = $this->createPendingRequests($employee);
        $this->approveRun($this->computePeriod($this->createPeriod()));

        return $pending;
    }

    public function test_a_correction_for_an_approved_period_is_refused(): void
    {
        $pending = $this->approveFortnightWithPendingRequests();

        $this->actAsAdmin()->putJson(self::TIME_CORRECTIONS_URL.'/'.$pending['correction']->id.'/approve')
            ->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
    }

    public function test_overtime_for_an_approved_period_is_refused(): void
    {
        $pending = $this->approveFortnightWithPendingRequests();

        $this->actAsAdmin()->putJson(self::OVERTIME_REQUESTS_URL.'/'.$pending['overtime']->id.'/approve')
            ->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
    }

    public function test_leave_for_an_approved_period_is_refused(): void
    {
        $pending = $this->approveFortnightWithPendingRequests();

        $this->actAsAdmin()->putJson(self::HR_URL.'/leave-requests/'.$pending['leave']->id.'/approve')
            ->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
    }

    public function test_a_used_statutory_version_is_locked(): void
    {
        $this->createEmployeeWithRecurringItem(true);
        $usedVersion = StatutoryTableVersion::where('agency', StatutoryTableVersion::AGENCY_SSS)->orderBy('id')->firstOrFail();
        $unusedDraftId = $this->copySeededVersion()->assertCreated()->json('statutory_table.id');

        $this->assertTrue($usedVersion->isLockedByPayroll());
        $this->assertFalse(StatutoryTableVersion::findOrFail($unusedDraftId)->isLockedByPayroll());
        // a draft that an approved line froze can no longer change or go
        DB::table('payroll_run_lines')->update(['sss_version_id' => $unusedDraftId]);
        $this->actAsAdmin()->deleteJson(self::STATUTORY_TABLES_URL.'/'.$unusedDraftId)
            ->assertUnprocessable()->assertExactJson(['message' => StatutoryTableController::NOT_EDITABLE_MESSAGE]);
    }

    public function test_a_newer_version_still_end_dates_a_used_one(): void
    {
        $this->createEmployeeWithRecurringItem(true);
        $usedVersion = StatutoryTableVersion::where('agency', StatutoryTableVersion::AGENCY_SSS)->orderBy('id')->firstOrFail();
        $newerId = $this->copySeededVersion(['effective_from' => '2031-01-01', 'effective_to' => '2031-12-31'])->assertCreated()->json('statutory_table.id');

        $this->actAsAdmin()->putJson(self::STATUTORY_TABLES_URL.'/'.$newerId.'/activate')->assertOk();

        $this->assertNotNull($usedVersion->fresh()->effective_to);
        $this->assertTrue($usedVersion->fresh()->isLockedByPayroll());
    }

    public function test_a_used_recurring_item_can_only_change_its_end_date(): void
    {
        [$employee, $item] = $this->createEmployeeWithRecurringItem(true);
        $changes = [
            'amount' => ['amount' => '300.00'],
            'basis' => ['amount_basis' => EmployeeRecurringItem::AMOUNT_BASIS_PER_MONTH],
            'start date' => ['start_date' => '2020-02-01'],
            'cutoff' => ['cutoff' => EmployeeRecurringItem::CUTOFF_FIRST],
            'type' => ['pay_item_type_id' => $this->findType('OTHER_DEDUCTION')->id],
        ];

        foreach ($changes as $caseName => $override) {
            $this->actAsHr()->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload($item, $override))
                ->assertUnprocessable()->assertExactJson(['message' => EmployeeRecurringItem::LOCKED_MESSAGE]);
        }

        $this->actAsHr()->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload($item, ['end_date' => '2031-06-30']))->assertOk()->assertJsonPath('recurring_item.end_date', '2031-06-30');
        $this->assertSame('200.00', $item->fresh()->amount);
    }

    public function test_the_end_date_cannot_be_before_the_last_approved_period_but_the_period_end_is_accepted(): void
    {
        [$employee, $item] = $this->createEmployeeWithRecurringItem(true);
        $listed = $this->actAsHr()->getJson(self::HR_URL.'/employees/'.$employee->id.'/recurring-items')->assertOk()->json('recurring_items.0');
        $this->assertSame(['id', 'employee_id', 'pay_item_type', 'amount', 'amount_basis', 'start_date', 'end_date', 'cutoff', 'is_locked', 'min_end_date', 'created_at', 'updated_at'], array_keys($listed));
        $this->assertTrue($listed['is_locked']);
        $this->assertSame('2030-09-15', $listed['min_end_date']);

        $this->actAsHr()->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload($item, ['end_date' => '2030-09-14']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.end_date.0', EmployeeRecurringItem::END_DATE_LOCKED_MESSAGE);
        $this->actAsHr()->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload($item, ['end_date' => '2030-09-15']))->assertOk();
        $this->actAsHr()->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload($item, ['end_date' => null]))->assertOk();
    }

    public function test_a_used_recurring_item_cannot_be_deleted(): void
    {
        [$employee, $item] = $this->createEmployeeWithRecurringItem(true);

        $this->actAsHr()->deleteJson(self::RECURRING_ITEMS_URL.'/'.$item->id)->assertUnprocessable()->assertExactJson(['message' => EmployeeRecurringItem::LOCKED_MESSAGE]);

        $this->assertNotNull($item->fresh());
    }

    public function test_a_computed_run_locks_nothing(): void
    {
        [$employee, $item] = $this->createEmployeeWithRecurringItem(false);
        $pending = $this->createPendingRequests($employee);

        $this->actAsHr()->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload($item, ['amount' => '300.00']))->assertOk();
        $this->actAsAdmin()->putJson(self::TIME_CORRECTIONS_URL.'/'.$pending['correction']->id.'/approve')->assertOk();
        $this->actAsHr()->deleteJson(self::RECURRING_ITEMS_URL.'/'.$item->id)->assertNoContent();
        $this->assertSame('computed', PayrollRun::firstOrFail()->status);
    }

    public function test_c10_every_writer_takes_the_employee_lock_as_its_first_statement(): void
    {
        [$employee, $item] = $this->createEmployeeWithRecurringItem(false);
        $pending = $this->createPendingRequests($employee);
        $loan = EmployeeLoan::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id, 'start_date' => '2020-01-01']);
        $leaveBase = self::HR_URL.'/leave-requests/';
        $requests = [
            'correction approve' => fn () => $this->actAsAdmin()->putJson(self::TIME_CORRECTIONS_URL.'/'.$pending['correction']->id.'/approve'),
            'overtime approve' => fn () => $this->actAsAdmin()->putJson(self::OVERTIME_REQUESTS_URL.'/'.$pending['overtime']->id.'/approve'),
            'leave approve' => fn () => $this->actAsAdmin()->putJson($leaveBase.$pending['leave']->id.'/approve'),
            'leave reject' => fn () => $this->actAsAdmin()->putJson($leaveBase.$pending['leave']->id.'/reject'),
            'leave cancel' => fn () => $this->actAsHr()->putJson($leaveBase.$pending['leave']->id.'/cancel'),
            'loan update' => fn () => $this->actAsHr()->putJson(self::LOANS_URL.'/'.$loan->id, ['pay_item_type_id' => $loan->pay_item_type_id, 'principal' => '10000.00', 'amortization' => '1000.00', 'start_date' => '2020-01-01']),
            'recurring update' => fn () => $this->actAsHr()->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload($item)),
            'recurring delete' => fn () => $this->actAsHr()->deleteJson(self::RECURRING_ITEMS_URL.'/'.$item->id),
        ];
        // both tokens exist before the watch starts, so their setup queries are not mistaken for a writer's
        $this->actAsAdmin();
        $this->actAsHr();
        $firstSql = null;
        $isInTransaction = false;
        Event::listen(TransactionBeginning::class, function () use (&$isInTransaction) {
            $isInTransaction = true;
        });
        DB::listen(function ($query) use (&$isInTransaction, &$firstSql) {
            if ($isInTransaction && $firstSql === null) {
                $firstSql = $query->sql;
            }
        });

        foreach ($requests as $caseName => $send) {
            $firstSql = null;
            $isInTransaction = false;
            $this->assertInstanceOf(TestResponse::class, $send(), $caseName);

            $this->assertNotNull($firstSql, $caseName);
            $this->assertStringContainsString('from "employees"', $firstSql, $caseName);
        }
    }
}
