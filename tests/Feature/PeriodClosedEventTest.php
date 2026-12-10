<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Payment;
use App\Support\UnpostedEventFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class PeriodClosedEventTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
    }

    public function test_an_event_in_a_closed_month_is_listed_as_period_closed(): void
    {
        $assessment = $this->createBackfillAssessment('1000.00', '2030-03-10 09:00:00');
        $this->closeMonthDirectly(2030, 3);

        $event = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events.0');

        $this->assertSame([$assessment->id, UnpostedEventFinder::REASON_PERIOD_CLOSED], [$event['source_id'], $event['reason']]);
        $this->assertSame('Its accounting period is closed: reopen the month or post a manual adjustment.', $event['reason_message']);
    }

    public function test_post_pending_skips_closed_month_events(): void
    {
        $this->createBackfillAssessment('1000.00', '2030-03-10 09:00:00');
        $this->closeMonthDirectly(2030, 3);

        $this->postPending($this->adminToken)
            ->assertOk()
            ->assertJsonPath('posted_count', 0)
            ->assertJsonPath('failed_count', 0)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('failures', []);

        $this->assertSame(0, JournalEntry::count());
        $this->fetchUnposted($this->adminToken)->assertJsonPath('meta.total', 1);
    }

    public function test_after_a_reopen_the_event_posts_into_the_reopened_month(): void
    {
        $this->createBackfillAssessment('1000.00', '2030-03-10 09:00:00');
        $this->closeMonthDirectly(2030, 3);
        $this->reopenMonth($this->adminToken, ['year' => 2030, 'month' => 3, 'reason' => 'Late billing'])->assertOk();

        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('posted_count', 1)->assertJsonPath('skipped_count', 0);

        $this->assertSame('2030-03-10', JournalEntry::firstOrFail()->entry_date->toDateString());
    }

    public function test_open_and_closed_month_events_are_split_between_posted_and_skipped(): void
    {
        $this->createBackfillAssessment('1000.00', '2030-03-10 09:00:00');
        $this->createBackfillAssessment('2000.00', '2030-04-10 09:00:00');
        $this->closeMonthDirectly(2030, 3);

        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('posted_count', 1)->assertJsonPath('skipped_count', 1);

        $this->assertSame(['2030-04-10'], JournalEntry::all()->map(fn (JournalEntry $entry) => $entry->entry_date->toDateString())->all());
    }

    public function test_a_payment_void_reversal_in_a_closed_month_is_period_closed(): void
    {
        $assessment = $this->assessForPayments(self::TUITION_AMOUNT, ['2031-08-15']);
        $paymentId = $this->recordPayment($this->adminToken, $this->buildPaymentPayload($assessment['id']))->assertCreated()->json('payment.id');
        $this->closeMonthDirectly(2031, 2);

        $this->voidPayment($this->adminToken, $paymentId)->assertOk();

        $this->assertNull(JournalEntry::originalsFor(JournalEntry::buildForSource(Payment::findOrFail($paymentId)))->firstOrFail()->reversed_by_id);
        $this->assertSame([[UnpostedEventFinder::TYPE_PAYMENT_VOID, $paymentId, UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    public function test_the_dashboard_count_keeps_including_closed_month_events(): void
    {
        $this->createBackfillAssessment('1000.00', '2030-03-10 09:00:00');
        $this->closeMonthDirectly(2030, 3);

        $this->sendAs($this->adminToken, 'GET', '/api/mis/dashboard/accounting')
            ->assertOk()
            ->assertJsonPath('accounting.unposted_event_count', 1);
    }
}
