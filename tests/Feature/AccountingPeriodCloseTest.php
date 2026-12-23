<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingPeriodController;
use App\Models\AccountingPeriod;
use App\Models\CashierCloseout;
use App\Models\DisbursementVoucher;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\PeriodCloseChecker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class AccountingPeriodCloseTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideMonthEndEdges(): array
    {
        return [
            'the last day of the month is refused' => ['2030-03-31 10:00:00', false],
            'the first day of the next month is allowed' => ['2030-04-01 00:30:00', true],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function provideBadCloseBodies(): array
    {
        return [
            'missing year' => [['month' => 1], 'year'],
            'month zero' => [['year' => 2030, 'month' => 0], 'month'],
            'month thirteen' => [['year' => 2030, 'month' => 13], 'month'],
            'bad acknowledge flag' => [['year' => 2030, 'month' => 1, 'acknowledge_warnings' => 'maybe'], 'acknowledge_warnings'],
            'year below the minimum' => [['year' => 1999, 'month' => 1], 'year'],
        ];
    }

    public function test_accountant_closes_a_finished_month(): void
    {
        $this->closeMonth($this->accountantToken, ['year' => 2030, 'month' => 1])
            ->assertOk()
            ->assertJsonPath('accounting_year.periods.0.status', 'closed')
            ->assertJsonPath('accounting_year.periods.0.closed_by.id', User::where('email', 'accountant@school.test')->value('id'));

        $this->assertSame(1, AccountingPeriod::closed()->count());
    }

    public function test_admin_closes_a_finished_month_too(): void
    {
        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 2])
            ->assertOk()
            ->assertJsonPath('accounting_year.periods.1.status', 'closed');
    }

    #[DataProvider('provideMonthEndEdges')]
    public function test_month_end_edges(string $manilaNow, bool $isAllowed): void
    {
        $this->travelTo(CarbonImmutable::parse($manilaNow, self::PERIOD_MANILA));
        $closeResponse = $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 3]);

        if ($isAllowed) {
            $closeResponse->assertOk();

            return;
        }

        $closeResponse->assertUnprocessable()->assertJsonPath('blockers.0.code', PeriodCloseChecker::CODE_MONTH_NOT_ENDED);
    }

    public function test_a_future_month_is_refused(): void
    {
        $this->closeMonth($this->adminToken, ['year' => 2031, 'month' => 3])
            ->assertUnprocessable()
            ->assertJsonPath('message', AccountingPeriodController::CLOSE_REFUSED_MESSAGE)
            ->assertJsonPath('blockers.0', ['code' => 'month_not_ended', 'count' => null, 'message' => 'March 2031 has not ended yet.'])
            ->assertJsonPath('warnings', []);
    }

    public function test_an_earlier_open_month_with_entries_blocks(): void
    {
        $this->postManualEntry('2030-01-15', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 2])
            ->assertUnprocessable()
            ->assertJsonPath('blockers.0', ['code' => 'earlier_month_open', 'count' => null, 'message' => 'Close January 2030 first: it has posted entries and is still open.']);
    }

    public function test_an_earlier_month_without_entries_does_not_block(): void
    {
        $this->postManualEntry('2030-01-15', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);
        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])->assertOk();

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 3])->assertOk();
    }

    public function test_the_earliest_open_month_is_named_across_a_year_boundary(): void
    {
        $this->postManualEntry('2029-12-20', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('blockers.0.code', 'earlier_month_open')
            ->assertJsonPath('blockers.0.message', 'Close December 2029 first: it has posted entries and is still open.');
    }

    public function test_a_draft_entry_in_the_month_blocks(): void
    {
        $this->createDraftOn('2030-01-20');

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('blockers.0', ['code' => 'draft_entries', 'count' => 1, 'message' => 'Draft journal entries dated in this month: 1.']);
    }

    public function test_an_unposted_billing_event_in_the_month_blocks(): void
    {
        $this->createBackfillAssessment('1000.00', '2030-01-20 09:00:00');

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('blockers.0', ['code' => 'unposted_events', 'count' => 1, 'message' => 'Unposted billing and payroll events dated in this month: 1.']);
    }

    public function test_a_released_unposted_voucher_in_the_month_blocks(): void
    {
        DisbursementVoucher::factory()->released()->create(['release_date' => '2030-01-20']);

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('blockers.0.code', 'unposted_vouchers')
            ->assertJsonPath('blockers.0.count', 1)
            ->assertJsonCount(1, 'blockers');
    }

    public function test_a_refusal_lists_every_blocker_in_order(): void
    {
        $this->postManualEntry('2031-01-15', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);
        JournalEntry::factory()->create(['entry_date' => '2031-03-05']);
        $this->createBackfillAssessment('1000.00', '2031-03-06 09:00:00');
        DisbursementVoucher::factory()->released()->create(['release_date' => '2031-03-07']);

        $closeResponse = $this->closeMonth($this->adminToken, ['year' => 2031, 'month' => 3])->assertUnprocessable();

        $this->assertSame(
            ['month_not_ended', 'earlier_month_open', 'draft_entries', 'unposted_events', 'unposted_vouchers'],
            array_column($closeResponse->json('blockers'), 'code'),
        );
        $this->assertSame(self::ITEM_KEYS, array_keys($closeResponse->json('blockers.0')));
        $this->assertSame(['message', 'blockers', 'warnings'], array_keys($closeResponse->json()));
    }

    public function test_undeposited_closeouts_warn_until_acknowledged(): void
    {
        CashierCloseout::factory()->verified()->create(['business_date' => '2030-01-20']);

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('message', AccountingPeriodController::WARNINGS_UNACKNOWLEDGED_MESSAGE)
            ->assertJsonPath('blockers', [])
            ->assertJsonPath('warnings.0', ['code' => 'undeposited_closeouts', 'count' => 1, 'message' => 'Verified cashier closeouts in this month that are not fully deposited: 1.']);
        $this->assertSame(0, AccountingPeriod::closed()->count());
    }

    public function test_acknowledged_warnings_let_the_month_close(): void
    {
        CashierCloseout::factory()->verified()->create(['business_date' => '2030-01-20']);

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1, 'acknowledge_warnings' => true])
            ->assertOk()
            ->assertJsonPath('accounting_year.periods.0.status', 'closed');
    }

    public function test_closing_a_closed_month_is_refused(): void
    {
        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])->assertOk();

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(AccountingPeriodController::ALREADY_CLOSED_MESSAGE_FORMAT, 'January 2030')]);
    }

    public function test_refused_close_leaves_no_period_row(): void
    {
        $this->createDraftOn('2030-01-20');

        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])->assertUnprocessable();

        $this->assertSame(0, AccountingPeriod::count());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('provideBadCloseBodies')]
    public function test_close_rejects_bad_input(array $body, string $badField): void
    {
        $this->closeMonth($this->adminToken, $body)->assertUnprocessable()->assertJsonValidationErrors($badField);
    }
}
