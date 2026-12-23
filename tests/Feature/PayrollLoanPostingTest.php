<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanPayment;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Support\AccountBalanceCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class PayrollLoanPostingTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function findLoan(): EmployeeLoan
    {
        return EmployeeLoan::firstOrFail();
    }

    // E10 approved while September 2030 is closed: the run waits for Post pending
    private function createPendingE10Run(): PayrollRun
    {
        $run = $this->createComputedRun($this->createIndebtedEmployee()->id);
        $period = AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 9]);
        $this->approveViaApi($run)->assertOk()->assertJsonPath('payroll_run.status', 'approved');
        $period->delete();

        return $run->refresh();
    }

    private function readJournalCounter(): ?int
    {
        return DB::table('receipt_counters')->where('series', 'journal_voucher')->value('last_number');
    }

    public function test_e10_posting_reduces_the_loan_by_the_collected_200_with_one_payroll_payment(): void
    {
        $this->createPostedE10Run();

        $loan = $this->findLoan();
        $loanPayment = EmployeeLoanPayment::sole();
        $this->assertSame('9800.00', $loan->balance);
        $this->assertSame(['200.00', 'payroll', 'PR-000001', '2030-09-13', $loan->id], [$loanPayment->amount, $loanPayment->source, $loanPayment->payroll_reference, $loanPayment->paid_on->toDateString(), $loanPayment->employee_loan_id]);
    }

    public function test_the_reserve_is_zero_once_the_run_is_posted(): void
    {
        $this->createPostedE10Run();

        $loan = $this->findLoan();

        $this->assertTrue($loan->calculateReservedAmount()->isZero());
        $this->assertSame('9800.00', AccountBalanceCalculator::formatAmount($loan->calculateAvailableBalance()));
    }

    public function test_a_closed_period_leaves_the_balance_and_keeps_the_reserve(): void
    {
        $run = $this->createPendingE10Run();

        $loan = $this->findLoan();
        $this->assertSame('10000.00', $loan->balance);
        $this->assertSame('200.00', AccountBalanceCalculator::formatAmount($loan->calculateReservedAmount()));
        $this->assertSame(0, EmployeeLoanPayment::count());
        $this->assertNull($this->findRunEntry($run));
    }

    public function test_c6_post_pending_reduces_the_loan_once_even_when_run_twice(): void
    {
        $run = $this->createPendingE10Run();

        $this->actAsAdmin()->postJson(self::UNPOSTED_EVENTS_URL.'/post')->assertOk()->assertJsonPath('posted_count', 1);
        $this->actAsAdmin()->postJson(self::UNPOSTED_EVENTS_URL.'/post')->assertOk()->assertJsonPath('posted_count', 0);

        $this->assertSame('9800.00', $this->findLoan()->balance);
        $this->assertSame(1, EmployeeLoanPayment::count());
        $this->assertSame('paid', $run->refresh()->status);
        $this->assertNotNull($this->findRunEntry($run));
    }

    public function test_c3_a_loan_cancelled_before_post_pending_leaves_the_run_approved_and_writes_nothing(): void
    {
        $run = $this->createPendingE10Run();
        $this->findLoan()->forceFill(['status' => EmployeeLoan::STATUS_CANCELLED])->save();
        $counterBefore = $this->readJournalCounter();

        $this->actAsAdmin()->postJson(self::UNPOSTED_EVENTS_URL.'/post')->assertOk()
            ->assertJsonPath('posted_count', 0)
            ->assertJsonPath('failed_count', 1)
            ->assertJsonPath('failures.0.type', 'payroll_run')
            ->assertJsonPath('failures.0.reason', 'loan_refused');

        $this->assertSame('approved', $run->refresh()->status);
        $this->assertNull($run->journal_entry_id);
        $this->assertSame(0, EmployeeLoanPayment::count());
        $this->assertSame(0, JournalEntry::where('source', JournalEntry::SOURCE_PAYROLL_RUN)->count());
        $this->assertSame($counterBefore, $this->readJournalCounter());
        $this->assertSame('10000.00', $this->findLoan()->balance);
    }
}
