<?php

namespace Tests\Feature\Concerns;

use App\Models\AccountingPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

trait InteractsWithAccountingPeriods
{
    use InteractsWithReports;

    private const PERIODS_URL = '/api/mis/accounting-periods';

    private const CLOSE_URL = '/api/mis/accounting-periods/close';

    private const REOPEN_URL = '/api/mis/accounting-periods/reopen';

    private const PREPARE_URL = '/api/mis/year-end-closes/prepare';

    private const POST_YEAR_END_URL = '/api/mis/year-end-closes/post';

    private const UNDO_URL = '/api/mis/year-end-closes/undo';

    private const YEAR_KEYS = ['year', 'periods', 'all_months_closed', 'year_end_close', 'closing_preview', 'can_prepare_year_end'];

    private const PERIOD_KEYS = ['year', 'month', 'label', 'status', 'closed_by', 'closed_at', 'reopened_by', 'reopened_at', 'reopen_reason', 'entry_count', 'can_close', 'can_reopen'];

    private const YEAR_END_KEYS = [
        'id', 'year', 'status', 'prepared_by', 'prepared_at', 'posted_by', 'posted_at', 'journal_entry', 'reversal_entry',
        'undone_by', 'undone_at', 'undo_reason', 'can_post', 'can_undo',
    ];

    private const PREVIEW_KEYS = ['net_income', 'retained_earnings_account', 'lines'];

    private const ITEM_KEYS = ['code', 'count', 'message'];

    private const TEST_NOW = '2031-02-10 10:00:00';

    private const NET_INCOME = '7800.00';

    private const PERIOD_MANILA = 'Asia/Manila';

    private string $accountantToken;

    private string $secondAdminToken;

    private function setUpPeriodFixtures(): void
    {
        $this->setUpAssessmentFixtures();
        $this->travelTo(CarbonImmutable::parse(self::TEST_NOW, self::PERIOD_MANILA));
        $this->accountantToken = $this->createAccountantToken();
        $this->secondAdminToken = $this->createTokenFor(User::factory()->admin()->create(['email' => 'second@admin.test']));
    }

    /** @param  array<string, mixed>  $body */
    private function closeMonth(string $token, array $body): TestResponse
    {
        return $this->sendAs($token, 'POST', self::CLOSE_URL, $body);
    }

    /** @param  array<string, mixed>  $body */
    private function reopenMonth(string $token, array $body): TestResponse
    {
        return $this->sendAs($token, 'POST', self::REOPEN_URL, $body);
    }

    /** Bypasses the close checks, for tests that need a closed month holding a draft or an event. */
    private function closeMonthDirectly(int $year, int $month): AccountingPeriod
    {
        return AccountingPeriod::factory()->closed()->create(['year' => $year, 'month' => $month]);
    }

    private function createDraftOn(string $entryDate): int
    {
        $lines = [
            ['account_id' => $this->findAccountByCode('1010')->id, 'debit' => '100.00'],
            ['account_id' => $this->findAccountByCode('4010')->id, 'credit' => '100.00'],
        ];

        return $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL, ['entry_date' => $entryDate, 'description' => 'Period test draft', 'lines' => $lines])->assertCreated()->json('journal_entry.id');
    }

    private function closeAllMonths(int $year): void
    {
        foreach (range(1, AccountingPeriod::MONTHS_PER_YEAR) as $month) {
            $this->closeMonth($this->adminToken, ['year' => $year, 'month' => $month])->assertOk();
        }
    }

    private function fetchYear(string $token, int $year): TestResponse
    {
        return $this->sendAs($token, 'GET', self::PERIODS_URL.'?year='.$year);
    }

    /** @param  array<string, mixed>  $body */
    private function sendYearEnd(string $url, string $token, array $body): TestResponse
    {
        return $this->sendAs($token, 'POST', $url, $body);
    }

    /** Net income 7800.00: 4010 Cr 10000, 4090 Dr 500, 5030 Dr 2000, 4100 Cr 300. */
    private function seedYearLedger(int $year = 2030): void
    {
        $this->postManualEntry($year.'-01-15', [['1010', '10000.00', self::ZERO], ['4010', self::ZERO, '10000.00']]);
        $this->postManualEntry($year.'-03-10', [['4090', '500.00', self::ZERO], ['1010', self::ZERO, '500.00']]);
        $this->postManualEntry($year.'-06-20', [['5030', '2000.00', self::ZERO], ['1010', self::ZERO, '2000.00']]);
        $this->postManualEntry($year.'-09-05', [['1010', '300.00', self::ZERO], ['4100', self::ZERO, '300.00']]);
    }

    private function closeYearWithLedger(int $year): void
    {
        $this->seedYearLedger($year);
        $this->closeAllMonths($year);
        $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, ['year' => $year])->assertOk();
        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->adminToken, ['year' => $year])->assertOk();
    }

    /** @return array<string, mixed> the month's row of an accounting_year response */
    private function findPeriodRow(TestResponse $yearResponse, int $month): array
    {
        return $yearResponse->json('accounting_year.periods.'.($month - 1));
    }
}
