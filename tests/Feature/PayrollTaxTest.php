<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollTaxTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function logFirstFortnight(Employee $employee): void
    {
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
    }

    private function giveAllowance(Employee $employee, string $code, string $amount): void
    {
        EmployeeRecurringItem::factory()->create([
            'employee_id' => $employee->id,
            'pay_item_type_id' => $this->findType($code)->id,
            'amount' => $amount,
            'start_date' => '2020-01-01',
        ]);
    }

    public function test_e13_the_withholding_tax_follows_the_semi_monthly_brackets(): void
    {
        $period = $this->createPeriod();
        $expectedTaxByRate = ['20834.00' => '0.00', '24000.00' => '237.45', '60000.00' => '3604.10', '200000.00' => '21770.80'];
        $employees = [];

        foreach (array_keys($expectedTaxByRate) as $rate) {
            $employees[$rate] = $this->createPaidEmployee('monthly', $rate);
            $this->logFirstFortnight($employees[$rate]);
        }

        $run = $this->computePeriod($period);

        foreach ($expectedTaxByRate as $rate => $expectedTax) {
            $this->assertSame($expectedTax, $this->findLine($run, $employees[$rate])->withholding_tax, 'tax for '.$rate);
        }
    }

    public function test_the_employee_shares_reduce_the_taxable_pay(): void
    {
        $period = $this->createSecondPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('15000.00', $line->gross_pay);
        $this->assertNotSame('0.00', $line->employee_shares);
        $this->assertSame('13675.00', $line->taxable_pay);
    }

    public function test_a_de_minimis_allowance_is_paid_but_not_taxed(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFirstFortnight($employee);
        $this->giveAllowance($employee, 'RICE', '1000.00');

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('16000.00', $line->gross_pay);
        $this->assertSame('15000.00', $line->taxable_pay);
    }

    public function test_a_minimum_wage_earner_basic_pay_and_premiums_are_not_taxed(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('daily', '800.00', ['is_minimum_wage_earner' => true]);
        $this->logFirstFortnight($employee);
        $this->logFullDays($employee, ['2030-09-07'], '08:00:00', '12:00:00');
        $this->approveOvertime($employee, '2030-09-07', '4.00');

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('8520.00', $line->gross_pay);
        $this->assertSame('0.00', $line->taxable_pay);
        $this->assertTrue($line->is_minimum_wage_earner);
    }

    public function test_a_minimum_wage_earner_taxable_allowance_is_still_taxed(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('daily', '800.00', ['is_minimum_wage_earner' => true]);
        $this->logFirstFortnight($employee);
        $this->giveAllowance($employee, 'TRANSPORTATION', '5000.00');

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('5000.00', $line->taxable_pay);
    }

    public function test_the_bracket_edge_at_10417_01_is_taxed_from_the_second_bracket(): void
    {
        $period = $this->createPeriod();
        $expectedTaxByRate = ['20834.00' => '0.00', '20834.02' => '0.00', '20840.00' => '0.45'];
        $employees = [];

        foreach (array_keys($expectedTaxByRate) as $rate) {
            $employees[$rate] = $this->createPaidEmployee('monthly', $rate);
            $this->logFirstFortnight($employees[$rate]);
        }

        $run = $this->computePeriod($period);

        foreach ($expectedTaxByRate as $rate => $expectedTax) {
            $this->assertSame($expectedTax, $this->findLine($run, $employees[$rate])->withholding_tax, 'tax for '.$rate);
        }
    }
}
