<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class PeriodReportTieOutTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    private const STATEMENT_QUERY = 'from=2030-01-01&to=2030-12-31';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
        $this->seedYearLedger();
        $this->closeAllMonths(2030);
        $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, ['year' => 2030])->assertOk();
    }

    private function postYearEnd(): void
    {
        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->adminToken, ['year' => 2030])->assertOk();
    }

    /** @return array<string, mixed> */
    private function fetchBalanceSheet(string $asOf): array
    {
        return $this->fetchReport('balance-sheet', 'as_of='.$asOf)->assertOk()->json('balance_sheet');
    }

    public function test_the_income_statement_is_identical_before_and_after_the_close(): void
    {
        $before = $this->fetchReport('income-statement', self::STATEMENT_QUERY)->assertOk()->json('income_statement');

        $this->postYearEnd();

        $this->assertSame($before, $this->fetchReport('income-statement', self::STATEMENT_QUERY)->json('income_statement'));
        $this->assertSame(self::NET_INCOME, $before['net_income']);
    }

    public function test_the_balance_sheet_total_is_identical_across_the_close_and_shows_retained_earnings(): void
    {
        $totalsBefore = [$this->fetchBalanceSheet('2030-12-31')['total_liabilities_and_equity'], $this->fetchBalanceSheet('2031-01-31')['total_liabilities_and_equity']];

        $this->postYearEnd();

        $afterYearEnd = $this->fetchBalanceSheet('2030-12-31');
        $afterNextMonth = $this->fetchBalanceSheet('2031-01-31');
        $this->assertSame($totalsBefore, [$afterYearEnd['total_liabilities_and_equity'], $afterNextMonth['total_liabilities_and_equity']]);
        $this->assertTrue($afterYearEnd['is_balanced'] && $afterNextMonth['is_balanced']);
        $retainedRow = collect($afterNextMonth['equity']['groups'])->pluck('rows')->flatten(1)->firstWhere('code', '3020');
        $this->assertSame(self::NET_INCOME, $retainedRow['amount']);
    }

    public function test_the_trial_balance_can_exclude_the_closing_entry(): void
    {
        $before = $this->fetchReport('trial-balance', 'as_of=2030-12-31')->assertOk()->json('trial_balance');
        $this->postYearEnd();

        $included = $this->fetchReport('trial-balance', 'as_of=2030-12-31')->assertOk()->json('trial_balance');
        $excluded = $this->fetchReport('trial-balance', 'as_of=2030-12-31&exclude_closing=1')->assertOk()->json('trial_balance');

        $this->assertFalse($included['exclude_closing']);
        $this->assertTrue($excluded['exclude_closing']);
        $this->assertNotSame($before['rows'], $included['rows']);
        $this->assertSame([$before['rows'], $before['totals']], [$excluded['rows'], $excluded['totals']]);
    }

    public function test_after_an_undo_the_statements_are_unchanged(): void
    {
        $statementBefore = $this->fetchReport('income-statement', self::STATEMENT_QUERY)->json('income_statement');
        $sheetBefore = $this->fetchBalanceSheet('2031-01-31');
        $this->postYearEnd();

        $this->sendYearEnd(self::UNDO_URL, $this->adminToken, ['year' => 2030, 'reason' => 'Audit adjustment'])->assertOk();

        $this->assertSame($statementBefore, $this->fetchReport('income-statement', self::STATEMENT_QUERY)->json('income_statement'));
        $this->assertSame($sheetBefore, $this->fetchBalanceSheet('2031-01-31'));
    }

    public function test_the_trial_balance_rejects_a_bad_exclude_closing_flag(): void
    {
        $this->fetchReport('trial-balance', 'exclude_closing=maybe')->assertUnprocessable()->assertJsonValidationErrors('exclude_closing');
    }
}
