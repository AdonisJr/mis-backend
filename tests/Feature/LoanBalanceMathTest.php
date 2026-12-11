<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanPayment;
use App\Models\PayPeriod;
use App\Support\PayrollInputFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class LoanBalanceMathTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private const FINDER_LOAN_KEYS = ['employee_loan_id', 'pay_item_type_id', 'code', 'amount', 'balance'];

    private Employee $employee;

    private PayPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = Employee::factory()->create();
        $this->period = PayPeriod::factory()->create(['start_date' => '2027-01-01', 'end_date' => '2027-01-15', 'pay_date' => '2027-01-15']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createLoan(array $overrides = []): EmployeeLoan
    {
        return EmployeeLoan::factory()->create(['employee_id' => $this->employee->id, 'start_date' => '2027-01-01', ...$overrides]);
    }

    private function buildPayrollPayment(string $amount): EmployeeLoanPayment
    {
        return new EmployeeLoanPayment(['amount' => $amount, 'source' => EmployeeLoanPayment::SOURCE_PAYROLL, 'pay_period_id' => $this->period->id, 'paid_on' => '2027-01-15']);
    }

    /** @return list<array<string, mixed>> */
    private function findAmortizations(): array
    {
        return (new PayrollInputFinder($this->employee, $this->period))->findLoanAmortizations();
    }

    public function test_the_number_of_payments_rounds_up(): void
    {
        $evenLoan = $this->createLoan(['principal' => '9000.00', 'balance' => '9000.00', 'amortization' => '3000.00']);
        $unevenLoan = $this->createLoan(['principal' => '9000.01', 'balance' => '9000.01', 'amortization' => '3000.00']);

        $this->assertSame(3, $evenLoan->countPayments());
        $this->assertSame(4, $unevenLoan->countPayments());
        $this->assertSame(4, $unevenLoan->countRemainingPayments());
    }

    public function test_a_payroll_payment_reduces_the_balance_and_the_loan_is_paid_at_exactly_zero(): void
    {
        $loan = $this->createLoan(['principal' => '4000.00', 'balance' => '4000.00']);

        $loan->recordPayment($this->buildPayrollPayment('3000.00'));
        $loan->refresh();

        $this->assertSame(['1000.00', 'active', 1], [$loan->balance, $loan->status, $loan->countRemainingPayments()]);
        $this->assertSame(1, $loan->payments()->count());

        $loan->recordPayment($this->buildPayrollPayment('1000.00'));
        $loan->refresh();

        $this->assertSame(['0.00', 'paid', 0], [$loan->balance, $loan->status, $loan->countRemainingPayments()]);
        $this->assertSame('payroll', $loan->payments()->first()->source);
    }

    public function test_overpayment_throws_and_saves_nothing(): void
    {
        $activeLoan = $this->createLoan();
        $cancelledLoan = $this->createLoan(['status' => EmployeeLoan::STATUS_CANCELLED]);
        $rejectedAttempts = [[$activeLoan, '10000.01'], [$activeLoan, '0.00'], [$cancelledLoan, '100.00']];

        foreach ($rejectedAttempts as [$loan, $amount]) {
            try {
                $loan->recordPayment($this->buildPayrollPayment($amount));
                $this->fail('recordPayment accepted '.$amount);
            } catch (InvalidArgumentException) {
                $this->assertSame(0, EmployeeLoanPayment::count());
            }
        }

        $this->assertSame('10000.00', $activeLoan->refresh()->balance);
        $this->assertSame('10000.00', $cancelledLoan->refresh()->balance);
    }

    public function test_the_finder_amortization_is_capped_at_the_balance(): void
    {
        $loan = $this->createLoan(['balance' => '1000.00']);

        $amortizations = $this->findAmortizations();

        $this->assertCount(1, $amortizations);
        $this->assertSame(self::FINDER_LOAN_KEYS, array_keys($amortizations[0]));
        $this->assertSame([$loan->id, $loan->pay_item_type_id, $loan->payItemType->code, '1000.00', '1000.00'], array_values($amortizations[0]));
        $loan->forceFill(['balance' => '9000.00'])->save();
        $this->assertSame('3000.00', $this->findAmortizations()[0]['amount']);
    }

    public function test_cancelled_and_paid_loans_are_excluded(): void
    {
        $this->createLoan(['status' => EmployeeLoan::STATUS_CANCELLED]);
        $this->createLoan(['status' => EmployeeLoan::STATUS_PAID, 'balance' => '0.00']);

        $this->assertSame([], $this->findAmortizations());
    }

    public function test_a_loan_starting_on_the_period_end_is_included_and_the_day_after_is_not(): void
    {
        $startsOnEnd = $this->createLoan(['start_date' => '2027-01-15']);
        $this->createLoan(['start_date' => '2027-01-16']);

        $this->assertSame([$startsOnEnd->id], array_column($this->findAmortizations(), 'employee_loan_id'));
    }

    public function test_a_loan_already_paid_for_the_period_is_excluded(): void
    {
        $paidLoan = $this->createLoan();
        $openLoan = $this->createLoan();
        $paidLoan->recordPayment($this->buildPayrollPayment('3000.00'));

        $this->assertSame([$openLoan->id], array_column($this->findAmortizations(), 'employee_loan_id'));
        $otherPeriod = PayPeriod::factory()->create(['start_date' => '2027-01-16', 'end_date' => '2027-01-31', 'pay_date' => '2027-01-29']);
        $this->period = $otherPeriod;
        $this->assertSame([$paidLoan->id, $openLoan->id], array_column($this->findAmortizations(), 'employee_loan_id'));
    }
}
