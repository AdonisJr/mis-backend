<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\PayItemType;
use App\Models\PayrollDeferral;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollDeferralTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // a daily 500 employee with a recurring cash advance of 1500 and an SSS loan of 1000 a period
    private function createIndebtedEmployee(): Employee
    {
        $employee = $this->createPaidEmployee('daily', '500.00');
        EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('CASH_ADVANCE')->id, 'amount' => '1500.00', 'start_date' => '2020-01-01']);
        EmployeeLoan::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id, 'principal' => '10000.00', 'amortization' => '1000.00', 'balance' => '10000.00', 'start_date' => '2020-01-01']);

        return $employee;
    }

    private function addAdjustment(PayrollRun $run, Employee $employee, string $code, string $amount): PayrollRunAdjustment
    {
        return PayrollRunAdjustment::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $employee->id, 'pay_item_type_id' => $this->findType($code)->id, 'amount' => $amount]);
    }

    // four present days of the first fortnight: 2000 gross
    private function logFourDays(Employee $employee): void
    {
        $this->logFullDays($employee, ['2030-09-02', '2030-09-03', '2030-09-04', '2030-09-05']);
    }

    /** @return array<string, array{amount: string, deferred: string}> */
    private function describeDeductions(Employee $employee, PayrollRun $run): array
    {
        return $this->findLine($run, $employee)->items->where('kind', 'deduction')->mapWithKeys(fn ($item) => [$item->code => ['amount' => $item->amount, 'deferred' => $item->deferred_amount]])->all();
    }

    public function test_e10_the_pay_covers_the_deductions_in_order_and_the_loan_takes_the_rest(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createIndebtedEmployee();
        $this->logFourDays($employee);
        $run = $this->createRegularRun($period);
        $this->addAdjustment($run, $employee, 'OTHER_DEDUCTION', '300.00');

        $line = $this->findLine($this->computeRun($run), $employee);

        $this->assertSame([
            'CASH_ADVANCE' => ['amount' => '1500.00', 'deferred' => '0.00'],
            'OTHER_DEDUCTION' => ['amount' => '300.00', 'deferred' => '0.00'],
            'SSS_LOAN' => ['amount' => '200.00', 'deferred' => '800.00'],
        ], $this->describeDeductions($employee, $run));
        $this->assertSame('0.00', $line->net_pay);
        $this->assertSame('800.00', $line->deferred);
        $this->assertContains('deferred_deductions', $line->warnings);
    }

    public function test_e11_a_deferred_adjustment_is_stored_and_collected_by_the_next_run(): void
    {
        $firstPeriod = $this->createPeriod();
        $employee = $this->createIndebtedEmployee();
        $this->logFourDays($employee);
        $firstRun = $this->createRegularRun($firstPeriod);
        $this->addAdjustment($firstRun, $employee, 'OTHER_DEDUCTION', '900.00');

        $this->assertSame([
            'CASH_ADVANCE' => ['amount' => '1500.00', 'deferred' => '0.00'],
            'OTHER_DEDUCTION' => ['amount' => '500.00', 'deferred' => '400.00'],
            'SSS_LOAN' => ['amount' => '0.00', 'deferred' => '1000.00'],
        ], $this->describeDeductions($employee, $this->computeRun($firstRun)));
        $this->approveRun($firstRun);
        $this->assertSame(['400.00'], PayrollDeferral::pluck('amount')->all());

        $this->travelToManila('2030-10-02 12:00:00');
        $secondPeriod = $this->createSecondPeriod();
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));
        $secondRun = $this->computePeriod($secondPeriod);

        $deferredItem = $this->findLine($secondRun, $employee)->items->firstWhere('source', 'deferred');
        $this->assertSame('400.00', $deferredItem->amount);
        $this->assertSame('OTHER_DEDUCTION', $deferredItem->code);
    }

    public function test_a_deferral_is_collected_once(): void
    {
        $firstPeriod = $this->createPeriod();
        $employee = $this->createIndebtedEmployee();
        $this->logFourDays($employee);
        $firstRun = $this->createRegularRun($firstPeriod);
        $this->addAdjustment($firstRun, $employee, 'OTHER_DEDUCTION', '900.00');
        $this->approveRun($this->computeRun($firstRun));
        $this->travelToManila('2030-10-02 12:00:00');
        $secondPeriod = $this->createSecondPeriod();
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $secondRun = $this->approveRun($this->computePeriod($secondPeriod));

        $deferral = PayrollDeferral::firstOrFail();
        $this->assertSame($this->findLine($secondRun, $employee)->id, $deferral->collected_line_id);
        $this->assertSame(0, PayrollDeferral::whereNull('collected_line_id')->count());
    }

    public function test_a_deferred_item_is_not_counted_in_the_bases_again(): void
    {
        $firstPeriod = $this->createPeriod();
        $baseType = PayItemType::factory()->deduction()->create(['taxable' => PayItemType::TAXABLE_YES, 'is_sss_base' => true]);
        $employee = $this->createPaidEmployee('daily', '500.00');
        $this->logFourDays($employee);
        $firstRun = $this->createRegularRun($firstPeriod);
        PayrollRunAdjustment::factory()->create(['payroll_run_id' => $firstRun->id, 'employee_id' => $employee->id, 'pay_item_type_id' => $baseType->id, 'amount' => '2500.00']);
        $firstLine = $this->findLine($this->computeRun($firstRun), $employee);
        $this->assertSame('500.00', $firstLine->deferred);
        $this->assertSame('0.00', $firstLine->taxable_pay);
        $this->approveRun($firstRun);
        $this->travelToManila('2030-10-02 12:00:00');
        $secondPeriod = $this->createSecondPeriod();
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $secondLine = $this->findLine($this->computePeriod($secondPeriod), $employee);

        $this->assertSame('500.00', $secondLine->items->firstWhere('source', 'deferred')->amount);
        $this->assertTrue(BigDecimal::of($secondLine->taxable_pay)->isEqualTo(BigDecimal::of($secondLine->gross_pay)->minus($secondLine->employee_shares)));
    }

    public function test_an_excluded_employee_keeps_the_deferral_for_a_later_run(): void
    {
        $firstPeriod = $this->createPeriod();
        $employee = $this->createIndebtedEmployee();
        $this->logFourDays($employee);
        $firstRun = $this->createRegularRun($firstPeriod);
        $this->addAdjustment($firstRun, $employee, 'OTHER_DEDUCTION', '900.00');
        $this->approveRun($this->computeRun($firstRun));
        $this->travelToManila('2030-10-02 12:00:00');
        $secondPeriod = $this->createSecondPeriod();
        $colleague = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($colleague, $this->listWeekdays('2030-09-16', '2030-09-30'));
        $secondRun = $this->createRegularRun($secondPeriod);
        $secondRun->members()->create(['employee_id' => $employee->id, 'is_excluded' => true, 'exclusion_reason' => 'On hold', 'excluded_by' => $this->findPreparer()->id]);

        $this->approveRun($this->computeRun($secondRun));

        $this->assertSame(0, $secondRun->lines()->where('employee_id', $employee->id)->count());
        $this->assertSame(1, PayrollDeferral::whereNull('collected_line_id')->count());
    }

    public function test_a_line_whose_pay_cannot_cover_the_shares_is_blocked_with_a_negative_net(): void
    {
        $period = $this->createSecondPeriod();
        $employee = $this->createPaidEmployee('daily', '500.00');
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, ['2030-09-16']);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertContains('negative_net', $line->blockers);
        $this->assertTrue($line->is_blocked);
        $this->assertTrue(BigDecimal::of($line->net_pay)->isNegative());
    }
}
