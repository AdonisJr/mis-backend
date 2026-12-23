<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRegisterTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return array{PayrollRun, Employee, Employee, Employee} a computed run: two employees of one department and one with none */
    private function createRunWithDepartments(): array
    {
        $department = Department::factory()->create(['name' => 'Science']);
        $first = $this->createPaidEmployee('monthly', '30000.00', ['department_id' => $department->id, 'last_name' => 'Abad']);
        $second = $this->createPaidEmployee('monthly', '20000.00', ['department_id' => $department->id, 'last_name' => 'Bautista']);
        $third = $this->createPaidEmployee('monthly', '10000.00', ['department_id' => null, 'last_name' => 'Cruz']);
        $run = $this->createRegularRun($this->createPeriod());
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments', ['employee_id' => $first->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '500.00', 'reason' => 'Test'])->assertCreated();

        return [$this->computeRun($run), $first, $second, $third];
    }

    /** @return array<string, mixed> */
    private function readRegister(PayrollRun $run): array
    {
        return $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/register')->assertOk()->json('payroll_register');
    }

    public function test_the_totals_tie_to_the_lines_and_the_response_has_the_documented_keys(): void
    {
        [$run, $first, $second, $third] = $this->createRunWithDepartments();

        $register = $this->readRegister($run);

        $this->assertSame(self::REGISTER_KEYS, array_keys($register));
        $this->assertSame(self::RUN_KEYS, array_keys($register['payroll_run']));
        $this->assertSame(['line_id', 'employee', 'amounts', ...self::MONEY_KEYS], array_keys($register['rows'][0]));
        $this->assertSame(['employee_count', 'amounts', ...self::MONEY_KEYS], array_keys($register['totals']));
        $this->assertSame(3, $register['totals']['employee_count']);
        $this->assertSame([$first->id, $second->id, $third->id], array_column(array_column($register['rows'], 'employee'), 'id'));

        foreach (self::MONEY_KEYS as $key) {
            $this->assertSame($run->fresh()->{$key}, $register['totals'][$key], $key);
            $this->assertSame(number_format(array_sum(array_column($register['rows'], $key)), 2, '.', ''), $register['totals'][$key], $key);
        }

        $this->assertSame('500.00', $register['totals']['amounts']['earning:HONORARIUM']);
        $this->assertSame('30000.00', $register['totals']['amounts']['earning:BASIC']);
    }

    public function test_the_department_totals_group_the_lines(): void
    {
        [$run, $first, $second, $third] = $this->createRunWithDepartments();

        $register = $this->readRegister($run);

        $departments = $register['department_totals'];
        $this->assertSame(['Science', null], array_map(fn (array $total) => $total['department']['name'] ?? null, $departments));
        $this->assertSame([2, 1], array_column($departments, 'employee_count'));
        $science = $this->findLine($run, $first)->gross_pay + $this->findLine($run, $second)->gross_pay;
        $this->assertSame(number_format($science, 2, '.', ''), $departments[0]['gross_pay']);
        $this->assertSame($this->findLine($run, $third)->gross_pay, $departments[1]['gross_pay']);
    }

    public function test_every_column_key_is_present_in_every_amounts_object(): void
    {
        [$run] = $this->createRunWithDepartments();

        $register = $this->readRegister($run);

        $columnKeys = array_column($register['columns'], 'key');
        $this->assertContains('earning:BASIC', $columnKeys);
        $this->assertContains('earning:HONORARIUM', $columnKeys);
        $this->assertSame(['key', 'kind', 'code', 'name'], array_keys($register['columns'][0]));
        $this->assertSame('earning:BASIC', $register['columns'][0]['key']);

        foreach ([...$register['rows'], ...$register['department_totals'], $register['totals']] as $entry) {
            $this->assertEqualsCanonicalizing($columnKeys, array_keys($entry['amounts']));
        }

        $this->assertSame('0.00', $register['rows'][1]['amounts']['earning:HONORARIUM']);
    }

    public function test_a_draft_run_gives_empty_objects(): void
    {
        $run = $this->createRegularRun($this->createPeriod());

        $response = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/register')->assertOk();

        $register = $response->json('payroll_register');
        $this->assertSame([], $register['columns']);
        $this->assertSame([], $register['rows']);
        $this->assertSame([], $register['department_totals']);
        $this->assertSame(0, $register['totals']['employee_count']);
        $this->assertStringContainsString('"amounts":{}', $response->getContent());
    }

    public function test_the_register_is_frozen_after_a_rename(): void
    {
        [$run, $first] = $this->createRunWithDepartments();
        $this->approveRun($run);
        $before = $this->readRegister($run);

        $this->findType('HONORARIUM')->forceFill(['name' => 'Renamed honorarium'])->save();
        $first->department->forceFill(['name' => 'Renamed department'])->save();
        $first->forceFill(['last_name' => 'Renamed'])->save();

        $this->assertSame($before, $this->readRegister($run));
        $this->assertSame('Science', $before['department_totals'][0]['department']['name']);
        $this->assertSame('Honorarium', collect($before['columns'])->firstWhere('key', 'earning:HONORARIUM')['name']);
    }
}
