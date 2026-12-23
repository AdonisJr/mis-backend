<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\PayrollRun;
use App\Models\PostingMapping;
use App\Support\PeriodCloseChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class PayrollPeriodLockTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    private const CLOSE_URL = '/api/mis/accounting-periods/close';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function closeSeptember(): AccountingPeriod
    {
        return AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 9]);
    }

    // E1 approved while September 2030 is closed
    private function createRunApprovedInClosedMonth(): PayrollRun
    {
        $this->createFullFortnightEmployee();
        $run = $this->createComputedRun();
        $this->closeSeptember();
        $this->approveViaApi($run)->assertOk()->assertJsonPath('payroll_run.status', 'approved');

        return $run->refresh();
    }

    public function test_c5_approval_in_a_closed_month_leaves_the_run_approved_with_the_period_closed_reason(): void
    {
        $run = $this->createRunApprovedInClosedMonth();

        $this->assertNull($this->findRunEntry($run));
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()
            ->assertJsonPath('payroll_run.posting.state', 'pending')
            ->assertJsonPath('payroll_run.posting.reason', 'period_closed');
    }

    public function test_c5_post_pending_skips_the_run_of_a_closed_month(): void
    {
        $run = $this->createRunApprovedInClosedMonth();

        $this->actAsAdmin()->postJson(self::UNPOSTED_EVENTS_URL.'/post')->assertOk()
            ->assertJsonPath('posted_count', 0)
            ->assertJsonPath('skipped_count', 1);

        $this->assertSame('approved', $run->refresh()->status);
    }

    public function test_an_unposted_payroll_run_blocks_the_september_close(): void
    {
        $this->createFullFortnightEmployee();
        $run = $this->createComputedRun();
        $this->unmapPurpose(PostingMapping::PURPOSE_SALARIES_PAYABLE);
        $this->approveViaApi($run)->assertOk();
        $this->travelToManila('2030-10-05 12:00:00');

        $this->actAsAdmin()->postJson(self::CLOSE_URL, ['year' => 2030, 'month' => 9])
            ->assertUnprocessable()
            ->assertJsonPath('blockers.0', ['code' => PeriodCloseChecker::CODE_UNPOSTED_EVENTS, 'count' => 1, 'message' => 'Unposted billing and payroll events dated in this month: 1.']);
    }

    public function test_c10_a_payment_dated_in_a_closed_month_is_saved_and_its_entry_waits(): void
    {
        $run = $this->createPostedE1Run();
        $this->closeSeptember();

        $this->recordRunPayment($run)->assertCreated()->assertJsonPath('payroll_run.status', 'paid');

        $events = $this->actAsAdmin()->getJson(self::UNPOSTED_EVENTS_URL)->assertOk()->json('unposted_events');
        $this->assertSame(1, $run->lines()->whereNotNull('payroll_payment_id')->count());
        $this->assertSame(['payroll_payment', 'period_closed'], [$events[0]['type'], $events[0]['reason']]);
    }
}
