<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\StoreEmployeeRateChangeRequest;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeRateChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class EmployeeRateChangeTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private string $hrToken;

    private User $hrUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrUser = User::factory()->hr()->create(['email' => 'hr@school.test']);
        $this->hrToken = $this->createTokenFor($this->hrUser);
    }

    private function rateUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/rate-changes';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRatePayload(array $overrides = []): array
    {
        return ['rate' => '25000.00', 'effective_date' => '2026-01-01', 'reason' => 'Annual adjustment', ...$overrides];
    }

    private function createRateRow(Employee $employee, string $effectiveDate, string $rate): EmployeeRateChange
    {
        return EmployeeRateChange::create([
            'employee_id' => $employee->id,
            'pay_basis' => 'monthly',
            'rate' => $rate,
            'effective_date' => $effectiveDate,
            'reason' => 'Seed',
            'recorded_by_user_id' => $this->hrUser->id,
        ]);
    }

    public function test_add_returns_201_with_keys_pay_basis_snapshot_and_recorder(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();

        $createResponse = $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['approved_by' => 'Ms. Principal']))
            ->assertCreated()
            ->assertJsonPath('rate_change.pay_basis', 'monthly')
            ->assertJsonPath('rate_change.rate', '25000.00')
            ->assertJsonPath('rate_change.approved_by', 'Ms. Principal')
            ->assertJsonPath('rate_change.recorded_by', ['id' => $this->hrUser->id, 'name' => $this->hrUser->name])
            ->assertJsonPath('current_rate', ['rate' => '25000.00', 'pay_basis' => 'monthly', 'effective_date' => '2026-01-01']);

        $this->assertSame(self::RATE_CHANGE_KEYS, array_keys($createResponse->json('rate_change')));
        $employee->update(['pay_basis' => 'daily']);
        $this->assertSame('monthly', EmployeeRateChange::firstOrFail()->pay_basis);
        $this->assertSame(1, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_RATE_CHANGE)->count());
        $this->assertSame(['rate'], EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_RATE_CHANGE)->firstOrFail()->changed_fields);
    }

    public function test_current_rate_is_the_latest_effective_row_not_in_the_future(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();
        $this->assertNull($this->withToken($this->hrToken)->getJson($this->rateUrl($employee))->json('current_rate'));

        $this->createRateRow($employee, '2024-01-01', '10000.00');
        $this->createRateRow($employee, '2025-06-01', '12000.00');
        $this->createRateRow($employee, now()->addYear()->toDateString(), '99000.00');

        $this->withToken($this->hrToken)->getJson($this->rateUrl($employee))
            ->assertOk()
            ->assertJsonPath('current_rate', ['rate' => '12000.00', 'pay_basis' => 'monthly', 'effective_date' => '2025-06-01']);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id)->assertJsonPath('employee.current_rate.rate', '12000.00');
    }

    public function test_adding_never_changes_earlier_rows(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();
        $earlierRow = $this->createRateRow($employee, '2024-01-01', '10000.00');

        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['rate' => '11000.50', 'effective_date' => '2025-01-01']))->assertCreated();

        $this->assertSame('10000.00', $earlierRow->fresh()->rate);
        $this->assertSame('2024-01-01', $earlierRow->fresh()->effective_date->toDateString());
        $this->assertSame(2, $employee->rateChanges()->count());
    }

    public function test_effective_date_must_follow_the_latest(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();
        $this->createRateRow($employee, '2025-06-01', '12000.00');

        foreach (['2025-06-01', '2025-05-31', '2020-01-01'] as $rejectedDate) {
            $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['effective_date' => $rejectedDate]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.effective_date.0', StoreEmployeeRateChangeRequest::EFFECTIVE_DATE_MESSAGE);
        }

        $this->assertSame(1, $employee->rateChanges()->count());
        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['effective_date' => '2025-06-02']))->assertCreated();
    }

    public function test_invalid_rate_values_are_refused(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();
        $invalidRates = ['0', '-1', '1.005', '1000000000.00', 'abc', null];

        foreach ($invalidRates as $invalidRate) {
            $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['rate' => $invalidRate]))->assertUnprocessable()->assertJsonValidationErrors('rate');
        }

        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['reason' => null]))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['effective_date' => '01/01/2026']))->assertUnprocessable()->assertJsonValidationErrors('effective_date');
        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['approved_by' => str_repeat('a', 151)]))->assertUnprocessable()->assertJsonValidationErrors('approved_by');
        $this->assertSame(0, $employee->rateChanges()->count());
    }

    public function test_an_employee_without_a_pay_basis_is_refused(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_basis.0', StoreEmployeeRateChangeRequest::NO_PAY_BASIS_MESSAGE);
    }

    public function test_a_separated_employee_is_refused_with_a_message(): void
    {
        $employee = Employee::factory()->withPayProfile()->separated()->create();

        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload())
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/rate-changes', $this->buildRatePayload())->assertNotFound();
    }

    public function test_list_orders_newest_effective_first_and_writes_a_view_sensitive_row(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();
        $this->createRateRow($employee, '2024-01-01', '10000.00');
        $this->createRateRow($employee, '2025-06-01', '12000.00');

        $listResponse = $this->withToken($this->hrToken)->getJson($this->rateUrl($employee))->assertOk()->assertJsonCount(2, 'rate_changes');

        $this->assertSame(['2025-06-01', '2024-01-01'], $listResponse->json('rate_changes.*.effective_date'));
        $this->assertSame(self::RATE_CHANGE_KEYS, array_keys($listResponse->json('rate_changes.0')));
        $viewRow = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_VIEW_SENSITIVE)->firstOrFail();
        $this->assertSame(['rate_changes'], $viewRow->changed_fields);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/rate-changes')->assertNotFound();
    }

    public function test_a_rate_change_audit_row_is_written_for_each_add(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();

        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['effective_date' => '2025-01-01']))->assertCreated();
        $this->withToken($this->hrToken)->postJson($this->rateUrl($employee), $this->buildRatePayload(['effective_date' => '2025-02-01']))->assertCreated();

        $this->assertSame(2, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_RATE_CHANGE)->count());
    }

    public function test_a_rate_change_has_no_update_or_delete_route(): void
    {
        $employee = Employee::factory()->withPayProfile()->create();
        $rateChange = $this->createRateRow($employee, '2024-01-01', '10000.00');

        $this->withToken($this->hrToken)->putJson($this->rateUrl($employee).'/'.$rateChange->id, $this->buildRatePayload())->assertStatus(404);
        $this->withToken($this->hrToken)->deleteJson($this->rateUrl($employee).'/'.$rateChange->id)->assertStatus(404);
        $this->withToken($this->hrToken)->putJson($this->rateUrl($employee), $this->buildRatePayload())->assertStatus(405);
    }
}
