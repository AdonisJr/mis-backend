<?php

namespace App\Support;

use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\User;
use App\Models\YearEndClose;
use Illuminate\Support\Collection;

/** The year view the accounting period endpoints return: 12 month rows plus the year-end close state. */
class AccountingYearBuilder
{
    private const DATE_FORMAT = 'Y-m-d';

    /** @var Collection<int, AccountingPeriod> */
    private Collection $storedPeriods;

    public function __construct(private readonly int $year, private readonly User $viewer) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $this->storedPeriods = AccountingPeriod::with(AccountingPeriod::DETAIL_RELATIONS)->where('year', $this->year)->get()->keyBy('month');
        $yearEndClose = YearEndClose::with(YearEndClose::DETAIL_RELATIONS)->where('year', $this->year)->orderByDesc('id')->first();
        $isAllClosed = $this->storedPeriods->filter(fn (AccountingPeriod $period) => $period->isClosed())->count() === AccountingPeriod::MONTHS_PER_YEAR;
        $isOpenForClose = $yearEndClose === null || $yearEndClose->isUndone();
        $isPreviewed = $isAllClosed && ($isOpenForClose || $yearEndClose->isPrepared());
        $closingBuilder = new YearEndClosingBuilder($this->year);

        return [
            'year' => $this->year,
            'periods' => $this->buildPeriodRows(),
            'all_months_closed' => $isAllClosed,
            'year_end_close' => $this->buildYearEndClose($yearEndClose, $isAllClosed),
            'closing_preview' => $isPreviewed ? $closingBuilder->build() : null,
            'can_prepare_year_end' => $isAllClosed && $isOpenForClose && $closingBuilder->hasBalances(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function buildPeriodRows(): array
    {
        $entryCounts = $this->countEntriesByMonth();
        $latestClosed = AccountingPeriod::findLatestClosed();
        $isYearPosted = YearEndClose::findCurrent($this->year)?->isPosted() ?? false;
        $rows = [];

        for ($month = 1; $month <= AccountingPeriod::MONTHS_PER_YEAR; $month++) {
            $period = $this->storedPeriods->get($month) ?? new AccountingPeriod(['year' => $this->year, 'month' => $month]);
            $isLatestClosed = $latestClosed !== null && $latestClosed->year === $this->year && $latestClosed->month === $month;
            $row = $this->buildPeriodRow($period, $entryCounts->get($month, 0));
            $row['can_reopen'] = $period->isClosed() && $this->isAdminViewer() && $isLatestClosed && ! $isYearPosted;
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string, mixed> every key but can_reopen, which needs the year-wide context */
    private function buildPeriodRow(AccountingPeriod $period, int $entryCount): array
    {
        return [
            'year' => $period->year,
            'month' => $period->month,
            'label' => $period->getLabel(),
            'status' => $period->status,
            'closed_by' => $this->buildUserSummary($period->closer),
            'closed_at' => $period->closed_at,
            'reopened_by' => $this->buildUserSummary($period->reopener),
            'reopened_at' => $period->reopened_at,
            'reopen_reason' => $period->reopen_reason,
            'entry_count' => $entryCount,
            'can_close' => ! $period->isClosed() && $period->getEndDate()->format(self::DATE_FORMAT) < today()->format(self::DATE_FORMAT),
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildYearEndClose(?YearEndClose $close, bool $isAllClosed): ?array
    {
        if ($close === null) {
            return null;
        }

        return [
            'id' => $close->id,
            'year' => $close->year,
            'status' => $close->status,
            'prepared_by' => $this->buildUserSummary($close->preparer),
            'prepared_at' => $close->prepared_at,
            'posted_by' => $this->buildUserSummary($close->poster),
            'posted_at' => $close->posted_at,
            'journal_entry' => $this->buildEntrySummary($close->journalEntry),
            'reversal_entry' => $this->buildEntrySummary($close->reversalEntry),
            'undone_by' => $this->buildUserSummary($close->undoer),
            'undone_at' => $close->undone_at,
            'undo_reason' => $close->undo_reason,
            'can_post' => $close->isPrepared() && $this->isAdminViewer() && $close->prepared_by !== $this->viewer->id && $isAllClosed,
            'can_undo' => $close->isPosted() && $this->isAdminViewer() && $close->year === YearEndClose::findLatestPostedYear(),
        ];
    }

    /** @return Collection<int, int> posted entries per month number */
    private function countEntriesByMonth(): Collection
    {
        return JournalEntry::where('status', JournalEntry::STATUS_POSTED)
            ->whereDate('entry_date', '>=', $this->year.'-01-01')
            ->whereDate('entry_date', '<=', $this->year.'-12-31')
            ->pluck('entry_date')
            ->countBy(fn ($entryDate) => $entryDate->month);
    }

    private function isAdminViewer(): bool
    {
        return $this->viewer->hasRole(Role::ADMIN);
    }

    /** @return array{id: int, name: string}|null */
    private function buildUserSummary(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name] : null;
    }

    /** @return array{id: int, number: string|null}|null */
    private function buildEntrySummary(?JournalEntry $entry): ?array
    {
        return $entry ? ['id' => $entry->id, 'number' => $entry->number] : null;
    }
}
