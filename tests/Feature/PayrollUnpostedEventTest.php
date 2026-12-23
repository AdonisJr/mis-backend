<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\PayrollRun;
use App\Models\PostingMapping;
use App\Support\UnpostedEventFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class PayrollUnpostedEventTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    private const UNPOSTED_EVENT_KEYS = ['type', 'source_id', 'date', 'student', 'amount', 'reason', 'reason_message'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // E1 approved while salaries payable has no account, so it waits in Post pending
    private function createUnmappedE1Run(): PayrollRun
    {
        $this->createFullFortnightEmployee();
        $run = $this->createComputedRun();
        $this->unmapPurpose(PostingMapping::PURPOSE_SALARIES_PAYABLE);
        $this->approveViaApi($run)->assertOk()->assertJsonPath('payroll_run.status', 'approved');

        return $run->refresh();
    }

    /** @return list<array<string, mixed>> */
    private function listEvents(): array
    {
        return $this->actAsAdmin()->getJson(self::UNPOSTED_EVENTS_URL)->assertOk()->json('unposted_events');
    }

    public function test_c4_an_unmapped_net_pay_account_leaves_the_run_approved_as_a_pending_event(): void
    {
        $counterBefore = DB::table('receipt_counters')->where('series', 'journal_voucher')->value('last_number');

        $run = $this->createUnmappedE1Run();

        $events = $this->listEvents();
        $this->assertCount(1, $events);
        $this->assertSame(self::UNPOSTED_EVENT_KEYS, array_keys($events[0]));
        $this->assertSame(['payroll_run', $run->id, self::PAY_DATE, null, '15000.00', 'mapping_missing'], [$events[0]['type'], $events[0]['source_id'], $events[0]['date'], $events[0]['student'], $events[0]['amount'], $events[0]['reason']]);
        $this->assertSame(UnpostedEventFinder::REASON_MESSAGES['mapping_missing'], $events[0]['reason_message']);
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()
            ->assertJsonPath('payroll_run.status', 'approved')
            ->assertJsonPath('payroll_run.posting', ['state' => 'pending', 'reason' => 'mapping_missing', 'reason_message' => UnpostedEventFinder::REASON_MESSAGES['mapping_missing']]);
        $this->assertNull($run->journal_entry_id);
        $this->assertNull($this->findRunEntry($run));
        $this->assertSame($counterBefore, DB::table('receipt_counters')->where('series', 'journal_voucher')->value('last_number'));
    }

    public function test_mapping_the_account_again_and_running_post_pending_posts_the_run(): void
    {
        $run = $this->createUnmappedE1Run();
        PostingMapping::create(['purpose' => PostingMapping::PURPOSE_SALARIES_PAYABLE, 'account_id' => Account::where('code', '2130')->value('id')]);

        $this->actAsAdmin()->postJson(self::UNPOSTED_EVENTS_URL.'/post')->assertOk()->assertJsonPath('posted_count', 1)->assertJsonPath('failed_count', 0);

        $this->assertSame('posted', $run->refresh()->status);
        $this->assertSame($this->findRunEntry($run)->id, $run->journal_entry_id);
        $this->assertSame([], $this->listEvents());
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->assertJsonPath('payroll_run.posting', ['state' => 'posted', 'reason' => null, 'reason_message' => null]);
    }

    public function test_a_deactivated_net_pay_account_holds_the_payment_event_until_it_is_reactivated(): void
    {
        $run = $this->createPostedE1Run();
        $salariesPayable = Account::where('code', '2130')->firstOrFail();
        $salariesPayable->forceFill(['is_active' => false])->save();
        $this->recordRunPayment($run)->assertCreated();

        $events = $this->listEvents();
        $this->assertSame(['payroll_payment', self::PAYMENT_DATE, '14312.55', 'account_inactive'], [$events[0]['type'], $events[0]['date'], $events[0]['amount'], $events[0]['reason']]);

        $salariesPayable->forceFill(['is_active' => true])->save();
        $this->actAsAdmin()->postJson(self::UNPOSTED_EVENTS_URL.'/post')->assertOk()->assertJsonPath('posted_count', 1);

        $this->assertSame([], $this->listEvents());
    }

    public function test_the_detail_has_no_posting_before_approval_and_for_a_cancelled_run(): void
    {
        $this->createFullFortnightEmployee();
        $computedRun = $this->createComputedRun();
        $cancelledRun = PayrollRun::factory()->cancelled()->create();

        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$computedRun->id)->assertOk()->assertJsonPath('payroll_run.posting', null)->assertJsonPath('payroll_run.payments', []);
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$cancelledRun->id)->assertOk()->assertJsonPath('payroll_run.posting', null);
    }
}
