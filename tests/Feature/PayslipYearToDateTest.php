<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Support\PayslipSnapshotBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithPayslips;
use Tests\TestCase;

class PayslipYearToDateTest extends TestCase
{
    use InteractsWithPayslips;
    use RefreshDatabase;

    private const EXCLUDED = ['99999.00', '9999.00', '999.00'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        Storage::fake(config('hr.disk'));
    }

    /** @param list<string> $figures gross, tax, shares */
    private function addRun(string $runState, string $payDate, Employee $employee, array $figures): PayrollRun
    {
        $run = PayrollRun::factory()->{$runState}()->create(['pay_date' => $payDate]);
        $this->addLine($run, $employee, $figures);

        return $run;
    }

    /** @param list<string> $figures gross, tax, shares */
    private function addLine(PayrollRun $run, Employee $employee, array $figures): PayrollRunLine
    {
        return PayrollRunLine::factory()->create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'gross_pay' => $figures[0],
            'withholding_tax' => $figures[1],
            'employee_shares' => $figures[2],
        ]);
    }

    /** @return array<string, string> */
    private function buildYearToDate(PayrollRunLine $line): array
    {
        $line->load('run', 'items', 'employee.position', 'employee.loans', 'employee.leaveBalances.leaveType');

        return (new PayslipSnapshotBuilder($line))->build()['year_to_date'];
    }

    public function test_the_year_to_date_sums_earlier_locked_runs_of_the_year_and_this_one(): void
    {
        $employee = Employee::factory()->create();
        $this->addRun('posted', '2091-01-15', $employee, ['10000.00', '500.00', '800.00']);
        $this->addRun('paid', '2091-01-31', $employee, ['10000.00', '500.00', '800.00']);
        $this->addRun('approved', '2091-02-13', Employee::factory()->create(), self::EXCLUDED);
        $lowerOffCycle = $this->addRun('approved', '2091-02-13', $employee, ['1500.00', '0.00', '0.00']);
        $thisRun = $this->addRun('approved', '2091-02-13', $employee, ['12000.00', '700.00', '900.00']);
        $this->addRun('cancelled', '2091-02-05', $employee, self::EXCLUDED);
        $this->addRun('computed', '2091-02-10', $employee, self::EXCLUDED);
        $this->addRun('approved', '2091-02-13', $employee, self::EXCLUDED);
        $this->addRun('posted', '2091-02-27', $employee, self::EXCLUDED);
        $this->addRun('posted', '2090-12-31', $employee, self::EXCLUDED);

        $yearToDate = $this->buildYearToDate($thisRun->lines()->firstOrFail());

        $this->assertLessThan($thisRun->id, $lowerOffCycle->id);
        $this->assertSame(['gross_pay' => '33500.00', 'withholding_tax' => '1700.00', 'employee_shares' => '2500.00'], $yearToDate);
    }

    public function test_another_employees_lines_are_ignored(): void
    {
        $employee = Employee::factory()->create();
        $thisRun = $this->addRun('posted', '2091-02-13', $employee, ['100.00', '10.00', '5.00']);
        $this->addLine($thisRun, Employee::factory()->create(), self::EXCLUDED);
        $this->addRun('posted', '2091-01-10', Employee::factory()->create(), self::EXCLUDED);

        $yearToDate = $this->buildYearToDate($thisRun->lines()->where('employee_id', $employee->id)->firstOrFail());

        $this->assertSame(['gross_pay' => '100.00', 'withholding_tax' => '10.00', 'employee_shares' => '5.00'], $yearToDate);
    }

    public function test_the_snapshot_keeps_the_year_to_date_when_an_earlier_run_is_approved_later(): void
    {
        $run = $this->createF1Run();
        $line = $run->lines()->firstOrFail();
        $this->generatePayslips($run);
        $this->addRun('posted', '2091-01-10', $line->employee, ['5000.00', '100.00', '100.00']);
        $payslip = $line->payslip()->firstOrFail();
        $payslip->forceFill(['generated_at' => null, 'file_path' => null])->save();

        $this->generatePayslips($run);

        $this->assertSame('14880.00', $payslip->refresh()->snapshot['year_to_date']['gross_pay']);
    }

    public function test_c11_a_first_run_of_the_year_counts_only_itself(): void
    {
        $employee = Employee::factory()->create();
        $this->addRun('posted', '2090-12-31', $employee, self::EXCLUDED);
        $thisRun = $this->addRun('posted', '2091-01-01', $employee, ['700.00', '20.00', '30.00']);

        $yearToDate = $this->buildYearToDate($thisRun->lines()->firstOrFail());

        $this->assertSame(['gross_pay' => '700.00', 'withholding_tax' => '20.00', 'employee_shares' => '30.00'], $yearToDate);
        $this->assertSame(0, PayrollPayslip::count());
    }
}
