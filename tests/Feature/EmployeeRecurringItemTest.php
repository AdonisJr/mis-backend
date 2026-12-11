<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\StoreEmployeeRecurringItemRequest;
use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use App\Models\PayItemType;
use App\Models\PaySchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class EmployeeRecurringItemTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    private function buildItemsUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/recurring-items';
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildItemPayload(array $overrides = []): array
    {
        return [
            'pay_item_type_id' => PayItemType::findByCode('RICE')->id,
            'amount' => '1000.00',
            'amount_basis' => 'per_period',
            'start_date' => '2027-01-01',
            'end_date' => null,
            'cutoff' => 'every',
            ...$overrides,
        ];
    }

    public function test_list_returns_the_items_newest_start_first_with_the_exact_keys(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());
        $olderItem = EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'start_date' => '2090-01-01']);
        $newerItem = EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'start_date' => '2091-01-01']);
        EmployeeRecurringItem::factory()->create(['start_date' => '2092-01-01']);

        $listResponse = $this->withToken($this->hrToken)->getJson($this->buildItemsUrl($employee))->assertOk();

        $this->assertSame(self::RECURRING_ITEM_KEYS, array_keys($listResponse->json('recurring_items.0')));
        $this->assertSame(['id', 'kind', 'code', 'name'], array_keys($listResponse->json('recurring_items.0.pay_item_type')));
        $this->assertSame([$newerItem->id, $olderItem->id], array_column($listResponse->json('recurring_items'), 'id'));
    }

    public function test_create_returns_201_and_update_returns_200(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());

        $createResponse = $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($employee), $this->buildItemPayload(['end_date' => '2027-12-31']))
            ->assertCreated()
            ->assertJsonPath('recurring_item.amount', '1000.00')
            ->assertJsonPath('recurring_item.pay_item_type.code', 'RICE')
            ->assertJsonPath('recurring_item.end_date', '2027-12-31');
        $itemId = $createResponse->json('recurring_item.id');

        $this->withToken($this->hrToken)->putJson(self::RECURRING_ITEMS_URL.'/'.$itemId, $this->buildItemPayload(['amount' => 1500, 'amount_basis' => 'per_month']))
            ->assertOk()
            ->assertJsonPath('recurring_item.amount', '1500.00')
            ->assertJsonPath('recurring_item.amount_basis', 'per_month')
            ->assertJsonPath('recurring_item.end_date', null);
        $this->assertSame(1, $employee->recurringItems()->count());
    }

    public function test_delete_returns_204_even_for_a_separated_employee(): void
    {
        $activeItem = EmployeeRecurringItem::factory()->create();
        $separatedItem = EmployeeRecurringItem::factory()->create(['employee_id' => Employee::factory()->separated()]);

        $this->withToken($this->hrToken)->deleteJson(self::RECURRING_ITEMS_URL.'/'.$activeItem->id)->assertNoContent();
        $this->withToken($this->hrToken)->deleteJson(self::RECURRING_ITEMS_URL.'/'.$separatedItem->id)->assertNoContent();

        $this->assertSame(0, EmployeeRecurringItem::count());
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());
        $invalidCases = [
            'amount above the maximum' => [['amount' => '1000000000.00'], 'amount'],
            'three decimals' => [['amount' => '1.005'], 'amount'],
            'negative amount' => [['amount' => '-1'], 'amount'],
            'zero amount' => [['amount' => '0'], 'amount'],
            'missing amount' => [['amount' => null], 'amount'],
            'bad basis' => [['amount_basis' => 'per_year'], 'amount_basis'],
            'bad start date' => [['start_date' => '01/01/2027'], 'start_date'],
            'end before start' => [['end_date' => '2026-12-31'], 'end_date'],
            'bad cutoff' => [['cutoff' => 'third'], 'cutoff'],
            'text type' => [['pay_item_type_id' => 'abc'], 'pay_item_type_id'],
            'unknown type' => [['pay_item_type_id' => self::MISSING_ID], 'pay_item_type_id'],
        ];

        foreach ($invalidCases as $caseName => [$overrides, $errorKey]) {
            $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($employee), $this->buildItemPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
            $this->assertSame(0, $employee->recurringItems()->count(), $caseName);
        }
    }

    public function test_first_and_second_cutoffs_need_a_semi_monthly_schedule(): void
    {
        $semiEmployee = $this->createAssignedEmployee($this->findSeededSchedule());
        $weeklyEmployee = $this->createAssignedEmployee(PaySchedule::factory()->weekly()->create());

        $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($weeklyEmployee), $this->buildItemPayload(['cutoff' => 'first']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.cutoff.0', StoreEmployeeRecurringItemRequest::CUTOFF_SCHEDULE_MESSAGE);
        $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($weeklyEmployee), $this->buildItemPayload(['cutoff' => 'every']))->assertCreated();
        $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($semiEmployee), $this->buildItemPayload(['cutoff' => 'first']))->assertCreated()->assertJsonPath('recurring_item.cutoff', 'first');
        $semiItemId = $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($semiEmployee), $this->buildItemPayload(['cutoff' => 'second']))->assertCreated()->json('recurring_item.id');
        $this->withToken($this->hrToken)->putJson(self::RECURRING_ITEMS_URL.'/'.$semiItemId, $this->buildItemPayload(['cutoff' => 'third']))->assertUnprocessable()->assertJsonValidationErrors('cutoff');
    }

    public function test_system_types_cannot_be_recurring_items_but_a_normal_type_can(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());

        foreach ([PayItemType::CODE_BASIC, PayItemType::CODE_ABSENCES, PayItemType::CODE_TARDINESS, PayItemType::CODE_SSS_LOAN, PayItemType::CODE_PAGIBIG_LOAN] as $systemCode) {
            $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($employee), $this->buildItemPayload(['pay_item_type_id' => PayItemType::findByCode($systemCode)->id]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.pay_item_type_id.0', StoreEmployeeRecurringItemRequest::SYSTEM_TYPE_MESSAGE);
        }

        $this->assertSame(0, $employee->recurringItems()->count());
        $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($employee), $this->buildItemPayload())->assertCreated();
    }

    public function test_a_separated_employee_cannot_get_or_change_an_item(): void
    {
        $separatedEmployee = Employee::factory()->separated()->create();
        $separatedItem = EmployeeRecurringItem::factory()->create(['employee_id' => $separatedEmployee->id]);
        $refusal = ['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE];

        $this->withToken($this->hrToken)->postJson($this->buildItemsUrl($separatedEmployee), $this->buildItemPayload())->assertUnprocessable()->assertExactJson($refusal);
        $this->withToken($this->hrToken)->putJson(self::RECURRING_ITEMS_URL.'/'.$separatedItem->id, $this->buildItemPayload())->assertUnprocessable()->assertExactJson($refusal);

        $this->assertSame('1000.00', $separatedItem->refresh()->amount);
        $this->assertSame(1, EmployeeRecurringItem::count());
    }

    public function test_a_missing_employee_or_item_answers_404(): void
    {
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/recurring-items')->assertNotFound();
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/recurring-items', $this->buildItemPayload())->assertNotFound();
        $this->withToken($this->hrToken)->putJson(self::RECURRING_ITEMS_URL.'/'.self::MISSING_ID, $this->buildItemPayload())->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson(self::RECURRING_ITEMS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_a_type_check_runs_on_update_too(): void
    {
        $item = EmployeeRecurringItem::factory()->create();

        $this->withToken($this->hrToken)
            ->putJson(self::RECURRING_ITEMS_URL.'/'.$item->id, $this->buildItemPayload(['pay_item_type_id' => PayItemType::findByCode('BASIC')->id]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_item_type_id.0', StoreEmployeeRecurringItemRequest::SYSTEM_TYPE_MESSAGE);
    }
}
