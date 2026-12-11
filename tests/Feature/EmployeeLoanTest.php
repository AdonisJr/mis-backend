<?php

namespace Tests\Feature;

use App\Http\Controllers\EmployeeLoanAdjustmentController;
use App\Http\Controllers\EmployeeLoanController;
use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\AdjustEmployeeLoanRequest;
use App\Http\Requests\StoreEmployeeLoanRequest;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanPayment;
use App\Models\PayItemType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class EmployeeLoanTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
        $this->employee = Employee::factory()->create();
    }

    private function buildLoansUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/loans';
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildLoanPayload(array $overrides = []): array
    {
        return [
            'pay_item_type_id' => PayItemType::findByCode('SSS_LOAN')->id,
            'principal' => '10000.00',
            'amortization' => '3000.00',
            'start_date' => '2027-01-01',
            ...$overrides,
        ];
    }

    private function createLoanThroughApi(): int
    {
        return $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload())->assertCreated()->json('loan.id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildAdjustmentPayload(array $overrides = []): array
    {
        return ['amount' => '1000.00', 'reason' => 'Cash payment at the cashier', 'paid_on' => '2020-01-10', ...$overrides];
    }

    public function test_create_returns_the_loan_with_its_projected_schedule(): void
    {
        $createResponse = $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload())->assertCreated();

        $this->assertSame(self::LOAN_DETAIL_KEYS, array_keys($createResponse->json('loan')));
        $createResponse->assertJsonPath('loan.balance', '10000.00')
            ->assertJsonPath('loan.principal', '10000.00')
            ->assertJsonPath('loan.number_of_payments', 4)
            ->assertJsonPath('loan.remaining_payments', 4)
            ->assertJsonPath('loan.status', 'active')
            ->assertJsonPath('loan.is_editable', true)
            ->assertJsonPath('loan.cancelled_at', null)
            ->assertJsonPath('loan.pay_item_type.code', 'SSS_LOAN')
            ->assertJsonPath('loan.payments', []);
        $this->assertSame(
            [['sequence' => 1, 'amount' => '3000.00', 'balance_after' => '7000.00'], ['sequence' => 2, 'amount' => '3000.00', 'balance_after' => '4000.00'], ['sequence' => 3, 'amount' => '3000.00', 'balance_after' => '1000.00'], ['sequence' => 4, 'amount' => '1000.00', 'balance_after' => '0.00']],
            $createResponse->json('loan.schedule'),
        );
        $this->assertSame(0, EmployeeLoanPayment::count());
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $invalidCases = [
            'principal above the maximum' => [['principal' => '1000000000.00'], 'principal'],
            'three decimals' => [['amortization' => '1.005'], 'amortization'],
            'negative principal' => [['principal' => '-1'], 'principal'],
            'zero amortization' => [['amortization' => '0'], 'amortization'],
            'missing principal' => [['principal' => null], 'principal'],
            'bad start date' => [['start_date' => '2027-02-30'], 'start_date'],
            'text type' => [['pay_item_type_id' => 'abc'], 'pay_item_type_id'],
            'unknown type' => [['pay_item_type_id' => self::MISSING_ID], 'pay_item_type_id'],
        ];

        foreach ($invalidCases as $caseName => [$overrides, $errorKey]) {
            $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
            $this->assertSame(0, EmployeeLoan::count(), $caseName);
        }
    }

    public function test_an_earning_type_or_an_amortization_above_the_principal_is_rejected(): void
    {
        $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload(['pay_item_type_id' => PayItemType::findByCode('RICE')->id]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_item_type_id.0', StoreEmployeeLoanRequest::LOAN_TYPE_MESSAGE);
        $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload(['principal' => '1000.00', 'amortization' => '1000.01']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.amortization.0', StoreEmployeeLoanRequest::AMORTIZATION_MESSAGE);
        $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload(['principal' => '1000.00', 'amortization' => '1000.00']))->assertCreated();
    }

    public function test_a_separated_employee_cannot_get_a_loan_but_can_wind_down_existing_ones(): void
    {
        $separatedEmployee = Employee::factory()->separated()->create();
        $cancellableLoan = EmployeeLoan::factory()->create(['employee_id' => $separatedEmployee->id]);
        $adjustableLoan = EmployeeLoan::factory()->create(['employee_id' => $separatedEmployee->id]);
        $refusal = ['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE];

        $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($separatedEmployee), $this->buildLoanPayload())->assertUnprocessable()->assertExactJson($refusal);
        $this->withToken($this->hrToken)->putJson(self::LOANS_URL.'/'.$adjustableLoan->id, $this->buildLoanPayload())->assertUnprocessable()->assertExactJson($refusal);
        $this->withToken($this->hrToken)->putJson(self::LOANS_URL.'/'.$cancellableLoan->id.'/cancel')->assertOk()->assertJsonPath('loan.status', 'cancelled');
        $this->withToken($this->hrToken)->postJson(self::LOANS_URL.'/'.$adjustableLoan->id.'/adjustments', $this->buildAdjustmentPayload())->assertCreated();

        $this->assertSame(2, EmployeeLoan::count());
    }

    public function test_update_resets_the_balance_while_the_loan_has_no_payment_and_is_refused_afterwards(): void
    {
        $loanId = $this->createLoanThroughApi();
        $loanUrl = self::LOANS_URL.'/'.$loanId;

        $this->withToken($this->hrToken)->putJson($loanUrl, $this->buildLoanPayload(['principal' => '6000.00', 'amortization' => '2000.00']))
            ->assertOk()
            ->assertJsonPath('loan.principal', '6000.00')
            ->assertJsonPath('loan.balance', '6000.00')
            ->assertJsonPath('loan.number_of_payments', 3);
        $this->withToken($this->hrToken)->postJson($loanUrl.'/adjustments', $this->buildAdjustmentPayload())->assertCreated();
        $this->withToken($this->hrToken)->putJson($loanUrl, $this->buildLoanPayload())->assertUnprocessable()->assertExactJson(['message' => EmployeeLoanController::NOT_EDITABLE_MESSAGE]);

        $this->assertSame('5000.00', EmployeeLoan::findOrFail($loanId)->balance);
    }

    public function test_cancel_works_once_and_keeps_the_balance(): void
    {
        $loanId = $this->createLoanThroughApi();
        $cancelUrl = self::LOANS_URL.'/'.$loanId.'/cancel';

        $this->withToken($this->hrToken)->putJson($cancelUrl)
            ->assertOk()
            ->assertJsonPath('loan.status', 'cancelled')
            ->assertJsonPath('loan.balance', '10000.00')
            ->assertJsonPath('loan.remaining_payments', 0)
            ->assertJsonPath('loan.schedule', []);
        $this->assertNotNull(EmployeeLoan::findOrFail($loanId)->cancelled_at);
        $this->withToken($this->hrToken)->putJson($cancelUrl)->assertUnprocessable()->assertExactJson(['message' => EmployeeLoanController::NOT_CANCELLABLE_MESSAGE]);
    }

    public function test_an_adjustment_reduces_the_balance_and_records_the_actor(): void
    {
        $loanId = $this->createLoanThroughApi();

        $adjustResponse = $this->withToken($this->hrToken)->postJson(self::LOANS_URL.'/'.$loanId.'/adjustments', $this->buildAdjustmentPayload(['amount' => 4000]))->assertCreated();

        $adjustResponse->assertJsonPath('loan.balance', '6000.00')->assertJsonPath('loan.remaining_payments', 2)->assertJsonPath('loan.is_editable', false);
        $this->assertSame(self::LOAN_PAYMENT_KEYS, array_keys($adjustResponse->json('loan.payments.0')));
        $adjustResponse->assertJsonPath('loan.payments.0.amount', '4000.00')
            ->assertJsonPath('loan.payments.0.source', 'manual_adjustment')
            ->assertJsonPath('loan.payments.0.reason', 'Cash payment at the cashier')
            ->assertJsonPath('loan.payments.0.paid_on', '2020-01-10')
            ->assertJsonPath('loan.payments.0.pay_period', null)
            ->assertJsonPath('loan.payments.0.recorded_by.id', User::where('email', 'hr@school.test')->value('id'));
    }

    public function test_an_adjustment_needs_a_reason_and_cannot_exceed_the_balance(): void
    {
        $loanId = $this->createLoanThroughApi();
        $adjustUrl = self::LOANS_URL.'/'.$loanId.'/adjustments';

        $this->withToken($this->hrToken)->postJson($adjustUrl, $this->buildAdjustmentPayload(['reason' => null]))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withToken($this->hrToken)->postJson($adjustUrl, $this->buildAdjustmentPayload(['reason' => '   ']))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withToken($this->hrToken)->postJson($adjustUrl, $this->buildAdjustmentPayload(['reason' => str_repeat('a', 501)]))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withToken($this->hrToken)->postJson($adjustUrl, $this->buildAdjustmentPayload(['amount' => '0']))->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->withToken($this->hrToken)->postJson($adjustUrl, $this->buildAdjustmentPayload(['paid_on' => today()->addDay()->toDateString()]))->assertUnprocessable()->assertJsonValidationErrors('paid_on');

        $this->withToken($this->hrToken)->postJson($adjustUrl, $this->buildAdjustmentPayload(['amount' => '7000.00']))->assertCreated();
        $this->withToken($this->hrToken)->postJson($adjustUrl, $this->buildAdjustmentPayload(['amount' => '5000.00']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', AdjustEmployeeLoanRequest::EXCEEDS_BALANCE_MESSAGE);

        $this->assertSame('3000.00', EmployeeLoan::findOrFail($loanId)->balance);
        $this->assertSame(1, EmployeeLoanPayment::count());
    }

    public function test_adjusting_to_exactly_zero_marks_the_loan_paid(): void
    {
        $loanId = $this->createLoanThroughApi();

        $this->withToken($this->hrToken)->postJson(self::LOANS_URL.'/'.$loanId.'/adjustments', $this->buildAdjustmentPayload(['amount' => '10000.00', 'paid_on' => null]))
            ->assertCreated()
            ->assertJsonPath('loan.balance', '0.00')
            ->assertJsonPath('loan.status', 'paid')
            ->assertJsonPath('loan.remaining_payments', 0)
            ->assertJsonPath('loan.payments.0.paid_on', today()->toDateString());
    }

    public function test_a_cancelled_or_paid_loan_cannot_be_adjusted(): void
    {
        $cancelledLoan = EmployeeLoan::factory()->cancelled()->create();
        $paidLoan = EmployeeLoan::factory()->paid()->create();

        foreach ([$cancelledLoan, $paidLoan] as $closedLoan) {
            $this->withToken($this->hrToken)->postJson(self::LOANS_URL.'/'.$closedLoan->id.'/adjustments', $this->buildAdjustmentPayload(['amount' => '100.00']))
                ->assertUnprocessable()
                ->assertExactJson(['message' => EmployeeLoanAdjustmentController::NOT_ACTIVE_MESSAGE]);
        }

        $this->assertSame(0, EmployeeLoanPayment::count());
    }

    public function test_list_and_detail_expose_the_exact_keys_and_missing_rows_answer_404(): void
    {
        $olderLoan = EmployeeLoan::factory()->create(['employee_id' => $this->employee->id, 'start_date' => '2090-01-01']);
        $newerLoan = EmployeeLoan::factory()->create(['employee_id' => $this->employee->id, 'start_date' => '2091-01-01']);
        EmployeeLoanPayment::factory()->create(['employee_loan_id' => $olderLoan->id]);

        $listResponse = $this->withToken($this->hrToken)->getJson($this->buildLoansUrl($this->employee))->assertOk();
        $detailResponse = $this->withToken($this->hrToken)->getJson(self::LOANS_URL.'/'.$olderLoan->id)->assertOk();

        $this->assertSame(self::LOAN_KEYS, array_keys($listResponse->json('loans.0')));
        $this->assertSame([$newerLoan->id, $olderLoan->id], array_column($listResponse->json('loans'), 'id'));
        $this->assertSame([true, false], array_column($listResponse->json('loans'), 'is_editable'));
        $this->assertSame(self::LOAN_DETAIL_KEYS, array_keys($detailResponse->json('loan')));
        $this->assertCount(1, $detailResponse->json('loan.payments'));
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/loans')->assertNotFound();
        $this->withToken($this->hrToken)->getJson(self::LOANS_URL.'/'.self::MISSING_ID)->assertNotFound();
        $this->withToken($this->hrToken)->putJson(self::LOANS_URL.'/'.self::MISSING_ID, $this->buildLoanPayload())->assertNotFound();
        $this->withToken($this->hrToken)->putJson(self::LOANS_URL.'/'.self::MISSING_ID.'/cancel')->assertNotFound();
        $this->withToken($this->hrToken)->postJson(self::LOANS_URL.'/'.self::MISSING_ID.'/adjustments', $this->buildAdjustmentPayload())->assertNotFound();
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/loans', $this->buildLoanPayload())->assertNotFound();
    }

    public function test_only_deductions_that_do_not_reduce_pay_bases_can_be_loans(): void
    {
        $baseFlaggedType = PayItemType::factory()->deduction()->create(['is_sss_base' => true]);
        $rejectedTypeIds = [PayItemType::findByCode('ABSENCES')->id, PayItemType::findByCode('TARDINESS')->id, $baseFlaggedType->id];

        foreach ($rejectedTypeIds as $rejectedTypeId) {
            $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload(['pay_item_type_id' => $rejectedTypeId]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.pay_item_type_id.0', StoreEmployeeLoanRequest::LOAN_TYPE_MESSAGE);
        }

        $this->assertSame(0, EmployeeLoan::count());

        foreach (['SSS_LOAN', 'PAGIBIG_LOAN', 'CASH_ADVANCE'] as $eligibleCode) {
            $this->withToken($this->hrToken)->postJson($this->buildLoansUrl($this->employee), $this->buildLoanPayload(['pay_item_type_id' => PayItemType::findByCode($eligibleCode)->id]))->assertCreated();
        }
    }

    public function test_the_type_catalog_flags_which_types_are_loan_eligible(): void
    {
        $typeRows = $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL)->assertOk()->json('pay_item_types');

        $eligibleCodes = array_column(array_filter($typeRows, fn (array $row) => $row['is_loan_eligible']), 'code');

        $this->assertEqualsCanonicalizing(['SSS_LOAN', 'PAGIBIG_LOAN', 'CASH_ADVANCE', 'OTHER_DEDUCTION'], $eligibleCodes);
    }
}
