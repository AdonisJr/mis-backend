<?php

namespace Tests\Feature;

use App\Models\PayPeriod;
use App\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunNumberingTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function createComputedRunOf(PayPeriod $period, string $from, string $to): PayrollRun
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays($from, $to));

        return $this->computeRun($this->createRegularRun($period));
    }

    private function readCounter(): int
    {
        return (int) DB::table('receipt_counters')->where('series', 'payroll_run')->value('last_number');
    }

    public function test_numbers_follow_one_series_without_gaps(): void
    {
        $firstRun = $this->createComputedRunOf($this->createPeriod(), '2030-09-02', '2030-09-13');
        $this->approveRun($firstRun);
        $secondRun = $this->computeRun($this->createRegularRun($this->createSecondPeriod()));
        $this->approveRun($secondRun);

        $this->assertSame('PR-000001', $firstRun->fresh()->run_number);
        $this->assertSame('PR-000002', $secondRun->fresh()->run_number);
        $this->assertSame(2, $this->readCounter());
    }

    public function test_c1_a_failure_after_the_number_is_taken_rolls_everything_back_and_the_next_approval_reuses_it(): void
    {
        $period = $this->createPeriod();
        $run = $this->createComputedRunOf($period, '2030-09-02', '2030-09-13');
        // created before the failing transaction, which would otherwise roll the approver back with it
        $this->findApprover();
        $isFailing = true;
        PayrollRun::saving(function (PayrollRun $saving) use (&$isFailing) {
            if ($isFailing && $saving->status === PayrollRun::STATUS_APPROVED) {
                throw new RuntimeException('Simulated failure after the number was allocated.');
            }
        });

        try {
            $this->approveRun($run);
            $this->fail('The approval should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure after the number was allocated.', $exception->getMessage());
        }

        $this->assertSame(0, $this->readCounter());
        $this->assertSame('open', $period->fresh()->status);
        $this->assertSame('computed', $run->fresh()->status);
        $this->assertNull($run->fresh()->run_number);
        $this->assertSame(0, DB::table('payroll_carried_days')->count());

        $isFailing = false;
        $this->approveRun($run->fresh());

        $this->assertSame('PR-000001', $run->fresh()->run_number);
    }

    public function test_a_refused_approval_uses_no_number(): void
    {
        $period = $this->createPeriod();
        $this->createScheduledEmployee(['pay_basis' => 'monthly']);
        $blockedRun = $this->computeRun($this->createRegularRun($period));

        try {
            $this->approveRun($blockedRun);
            $this->fail('The approval should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('run', $exception->errors());
        }

        $this->assertSame(0, $this->readCounter());
        $this->assertSame(0, PayrollRun::whereNotNull('run_number')->count());
    }
}
