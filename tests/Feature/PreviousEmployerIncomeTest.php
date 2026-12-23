<?php

namespace Tests\Feature;

use App\Http\Requests\StorePreviousEmployerIncomeRequest;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PreviousEmployerIncome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithYearEndPayroll;
use Tests\TestCase;

class PreviousEmployerIncomeTest extends TestCase
{
    use InteractsWithYearEndPayroll;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return array<string, mixed> */
    private function buildBody(array $overrides = []): array
    {
        return [
            'year' => 2091, 'employer_name' => 'Acme Corp', 'employer_tin' => '123-456-789-000',
            'taxable_compensation' => '150000.00', 'non_taxable_compensation' => '5000.50', 'tax_withheld' => '7500.00',
            ...$overrides,
        ];
    }

    private function buildUrl(Employee $employee): string
    {
        return self::EMPLOYEES_URL.'/'.$employee->id.'/previous-employer-incomes';
    }

    public function test_the_incomes_are_created_listed_updated_and_deleted_with_audit_rows(): void
    {
        $employee = Employee::factory()->create();

        $created = $this->actAsHr()->postJson($this->buildUrl($employee), $this->buildBody())->assertCreated();

        $this->assertSame(self::PREVIOUS_INCOME_KEYS, array_keys($created->json('previous_employer_income')));
        $this->assertSame(['year', 'employer_name', 'employer_tin', 'taxable_compensation', 'non_taxable_compensation', 'tax_withheld'], $this->readLastAuditFields('create'));
        $created->assertJsonPath('previous_employer_income.non_taxable_compensation', '5000.50')->assertJsonPath('previous_employer_income.updated_by', null);
        $incomeId = $created->json('previous_employer_income.id');
        PreviousEmployerIncome::factory()->create(['employee_id' => $employee->id, 'year' => 2092]);

        $listResponse = $this->actAsHr()->getJson($this->buildUrl($employee))->assertOk();

        $this->assertSame([2092, 2091], array_column($listResponse->json('previous_employer_incomes'), 'year'));
        $this->assertSame(['previous_employer_incomes'], $this->readLastAuditFields('payroll_view'));
        $this->actAsHr()->putJson(self::PREVIOUS_INCOMES_URL.'/'.$incomeId, $this->buildBody(['employer_name' => 'Beta Corp']))->assertOk()
            ->assertJsonPath('previous_employer_income.employer_name', 'Beta Corp')->assertJsonPath('previous_employer_income.updated_by.id', $this->findPreparer()->id);
        $this->assertSame('update', $this->readLastAuditFieldsAction());
        $this->actAsHr()->deleteJson(self::PREVIOUS_INCOMES_URL.'/'.$incomeId)->assertNoContent();
        $this->assertNull(PreviousEmployerIncome::find($incomeId));
        $this->assertSame(['previous_employer_incomes'], $this->readLastAuditFields('update'));
        $this->actAsHr()->getJson(self::EMPLOYEES_URL.'/999999/previous-employer-incomes')->assertNotFound();
        $this->actAsHr()->putJson(self::PREVIOUS_INCOMES_URL.'/999999', $this->buildBody())->assertNotFound();
        $this->actAsHr()->deleteJson(self::PREVIOUS_INCOMES_URL.'/999999')->assertNotFound();
    }

    private function readLastAuditFieldsAction(): string
    {
        return EmployeeAuditLog::where('action', 'update')->orderByDesc('id')->firstOrFail()->action;
    }

    public function test_one_income_per_employee_and_year(): void
    {
        $employee = Employee::factory()->create();
        $this->actAsHr()->postJson($this->buildUrl($employee), $this->buildBody())->assertCreated();
        $otherIncome = PreviousEmployerIncome::factory()->create(['employee_id' => $employee->id, 'year' => 2092]);

        $this->actAsHr()->postJson($this->buildUrl($employee), $this->buildBody())->assertUnprocessable()
            ->assertJsonPath('errors.year.0', StorePreviousEmployerIncomeRequest::DUPLICATE_YEAR_MESSAGE);
        $this->actAsHr()->putJson(self::PREVIOUS_INCOMES_URL.'/'.$otherIncome->id, $this->buildBody())->assertUnprocessable()
            ->assertJsonPath('errors.year.0', StorePreviousEmployerIncomeRequest::DUPLICATE_YEAR_MESSAGE);
        $this->actAsHr()->putJson(self::PREVIOUS_INCOMES_URL.'/'.$otherIncome->id, $this->buildBody(['year' => 2092]))->assertOk();
        $this->actAsHr()->postJson($this->buildUrl(Employee::factory()->create()), $this->buildBody())->assertCreated();
        $this->assertSame(3, PreviousEmployerIncome::count());
    }

    public function test_the_body_is_validated(): void
    {
        $employee = Employee::factory()->create();

        $this->actAsHr()->postJson($this->buildUrl($employee), [])->assertUnprocessable()
            ->assertJsonValidationErrors(['year', 'employer_name', 'taxable_compensation', 'non_taxable_compensation', 'tax_withheld']);
        $this->actAsHr()->postJson($this->buildUrl($employee), $this->buildBody(['taxable_compensation' => '-1.00']))->assertUnprocessable()->assertJsonValidationErrors(['taxable_compensation']);
        $this->actAsHr()->postJson($this->buildUrl($employee), $this->buildBody(['tax_withheld' => '10.005']))->assertUnprocessable()->assertJsonValidationErrors(['tax_withheld']);
        $this->actAsHr()->postJson($this->buildUrl($employee), $this->buildBody(['employer_name' => '']))->assertUnprocessable()->assertJsonValidationErrors(['employer_name']);
        $this->actAsHr()->postJson($this->buildUrl($employee), $this->buildBody(['year' => 1999]))->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->actAsHr()->postJson(self::EMPLOYEES_URL.'/999999/previous-employer-incomes', $this->buildBody())->assertNotFound();
        $this->assertSame(0, PreviousEmployerIncome::count());
    }

    public function test_a_separated_employee_is_allowed(): void
    {
        $separated = $this->createSeparatedEmployee();

        $this->actAsHr()->postJson($this->buildUrl($separated), $this->buildBody())->assertCreated();
        $this->actAsHr()->getJson($this->buildUrl($separated))->assertOk()->assertJsonCount(1, 'previous_employer_incomes');
    }
}
