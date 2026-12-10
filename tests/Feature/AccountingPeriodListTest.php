<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class AccountingPeriodListTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    private const MONTH_LABELS = [
        'January 2030', 'February 2030', 'March 2030', 'April 2030', 'May 2030', 'June 2030',
        'July 2030', 'August 2030', 'September 2030', 'October 2030', 'November 2030', 'December 2030',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function provideBadYears(): array
    {
        return ['below the minimum' => [1999], 'above the maximum' => [2100], 'not a number' => ['abc'], 'decimal' => ['2030.5']];
    }

    /**
     * @return array<string, array{int}>
     */
    public static function provideYearBounds(): array
    {
        return ['minimum' => [2000], 'maximum' => [2099]];
    }

    public function test_year_lists_twelve_labelled_periods_with_exact_keys(): void
    {
        $yearResponse = $this->fetchYear($this->accountantToken, 2030)->assertOk();

        $this->assertSame(['accounting_year'], array_keys($yearResponse->json()));
        $this->assertSame(self::YEAR_KEYS, array_keys($yearResponse->json('accounting_year')));
        $this->assertSame(self::MONTH_LABELS, array_column($yearResponse->json('accounting_year.periods'), 'label'));
        $this->assertSame(self::PERIOD_KEYS, array_keys($this->findPeriodRow($yearResponse, 1)));
        $this->assertSame(range(1, 12), array_column($yearResponse->json('accounting_year.periods'), 'month'));
        $yearResponse->assertJsonPath('accounting_year.all_months_closed', false)
            ->assertJsonPath('accounting_year.year_end_close', null)
            ->assertJsonPath('accounting_year.closing_preview', null)
            ->assertJsonPath('accounting_year.can_prepare_year_end', false)
            ->assertJsonPath('accounting_year.periods.0.status', 'open');
    }

    public function test_blank_year_defaults_to_the_current_manila_year(): void
    {
        $this->sendAs($this->accountantToken, 'GET', self::PERIODS_URL)
            ->assertOk()
            ->assertJsonPath('accounting_year.year', 2031);
    }

    public function test_closed_month_shows_who_closed_it_and_when(): void
    {
        $this->closeMonth($this->accountantToken, ['year' => 2030, 'month' => 1])->assertOk();

        $closedRow = $this->findPeriodRow($this->fetchYear($this->accountantToken, 2030), 1);

        $this->assertSame('closed', $closedRow['status']);
        $this->assertSame(['id', 'name'], array_keys($closedRow['closed_by']));
        $this->assertNotNull($closedRow['closed_at']);
        $this->assertNull($closedRow['reopened_by']);
    }

    public function test_entry_count_counts_posted_entries_of_every_kind_but_no_drafts(): void
    {
        $januaryEntryId = $this->postManualEntry('2030-01-31', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);
        $this->postManualEntry('2030-02-01', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);
        $this->reverseManualEntry($januaryEntryId, '2030-01-31');
        $this->createDraftOn('2030-01-20');

        $yearResponse = $this->fetchYear($this->accountantToken, 2030);

        $this->assertSame(2, $this->findPeriodRow($yearResponse, 1)['entry_count']);
        $this->assertSame(1, $this->findPeriodRow($yearResponse, 2)['entry_count']);
        $this->assertSame(0, $this->findPeriodRow($yearResponse, 3)['entry_count']);
    }

    public function test_can_close_is_true_only_for_open_months_that_have_ended(): void
    {
        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])->assertOk();

        $closedYear = $this->fetchYear($this->adminToken, 2030);
        $currentYear = $this->fetchYear($this->adminToken, 2031);

        $this->assertFalse($this->findPeriodRow($closedYear, 1)['can_close']);
        $this->assertTrue($this->findPeriodRow($closedYear, 2)['can_close']);
        $this->assertTrue($this->findPeriodRow($currentYear, 1)['can_close']);
        $this->assertFalse($this->findPeriodRow($currentYear, 2)['can_close']);
        $this->assertFalse($this->findPeriodRow($currentYear, 3)['can_close']);
    }

    public function test_can_reopen_is_admin_only_and_only_on_the_latest_closed_month(): void
    {
        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 1])->assertOk();
        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 2])->assertOk();

        $adminYear = $this->fetchYear($this->adminToken, 2030);
        $accountantYear = $this->fetchYear($this->accountantToken, 2030);

        $this->assertFalse($this->findPeriodRow($adminYear, 1)['can_reopen']);
        $this->assertTrue($this->findPeriodRow($adminYear, 2)['can_reopen']);
        $this->assertFalse($this->findPeriodRow($adminYear, 3)['can_reopen']);
        $this->assertFalse($this->findPeriodRow($accountantYear, 2)['can_reopen']);
    }

    public function test_can_prepare_year_end_needs_balances_to_close(): void
    {
        $this->seedYearLedger(2029);
        $this->closeAllMonths(2029);
        $this->closeAllMonths(2030);

        $this->fetchYear($this->adminToken, 2030)->assertJsonPath('accounting_year.all_months_closed', true)->assertJsonPath('accounting_year.can_prepare_year_end', false);
        $this->fetchYear($this->adminToken, 2029)->assertJsonPath('accounting_year.can_prepare_year_end', true);
        $this->assertSame(0, JournalEntry::where('source', JournalEntry::SOURCE_YEAR_END_CLOSE)->count());
    }

    #[DataProvider('provideBadYears')]
    public function test_year_rejects_bad_input(mixed $badYear): void
    {
        $this->sendAs($this->accountantToken, 'GET', self::PERIODS_URL.'?year='.$badYear)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('year');
    }

    #[DataProvider('provideYearBounds')]
    public function test_year_bounds_are_accepted(int $boundYear): void
    {
        $this->fetchYear($this->accountantToken, $boundYear)->assertOk()->assertJsonPath('accounting_year.year', $boundYear);
    }
}
