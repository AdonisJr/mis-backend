<?php

namespace App\Support;

use App\Models\AccountingPeriod;
use App\Models\CashierCloseout;
use App\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Every reason a month cannot be closed yet, plus the warnings the closer must acknowledge. */
class PeriodCloseChecker
{
    public const CODE_MONTH_NOT_ENDED = 'month_not_ended';

    public const CODE_EARLIER_MONTH_OPEN = 'earlier_month_open';

    public const CODE_DRAFT_ENTRIES = 'draft_entries';

    public const CODE_UNPOSTED_EVENTS = 'unposted_events';

    public const CODE_UNPOSTED_VOUCHERS = 'unposted_vouchers';

    public const CODE_UNDEPOSITED_CLOSEOUTS = 'undeposited_closeouts';

    public const MONTH_NOT_ENDED_MESSAGE_FORMAT = '%s has not ended yet.';

    public const EARLIER_MONTH_OPEN_MESSAGE_FORMAT = 'Close %s first: it has posted entries and is still open.';

    public const COUNT_MESSAGE_FORMATS = [
        self::CODE_DRAFT_ENTRIES => 'Draft journal entries dated in this month: %d.',
        self::CODE_UNPOSTED_EVENTS => 'Unposted billing and payroll events dated in this month: %d.',
        self::CODE_UNPOSTED_VOUCHERS => 'Released disbursement vouchers dated in this month that are not posted: %d.',
        self::CODE_UNDEPOSITED_CLOSEOUTS => 'Verified cashier closeouts in this month that are not fully deposited: %d.',
    ];

    private const DATE_FORMAT = 'Y-m-d';

    private readonly string $monthStart;

    private readonly string $monthEnd;

    public function __construct(private readonly AccountingPeriod $period)
    {
        $this->monthStart = $period->getStartDate()->format(self::DATE_FORMAT);
        $this->monthEnd = $period->getEndDate()->format(self::DATE_FORMAT);
    }

    /** @return array{blockers: list<array<string, mixed>>, warnings: list<array<string, mixed>>} */
    public function check(): array
    {
        $eventCounts = $this->countUnpostedEvents();
        $blockers = [
            $this->checkMonthEnded(),
            $this->checkEarlierMonths(),
            $this->buildCountItem(self::CODE_DRAFT_ENTRIES, $this->countDrafts()),
            $this->buildCountItem(self::CODE_UNPOSTED_EVENTS, $eventCounts['events']),
            $this->buildCountItem(self::CODE_UNPOSTED_VOUCHERS, $eventCounts['vouchers']),
        ];
        $warnings = [$this->buildCountItem(self::CODE_UNDEPOSITED_CLOSEOUTS, $this->countUndepositedCloseouts())];

        return [
            'blockers' => array_values(array_filter($blockers)),
            'warnings' => array_values(array_filter($warnings)),
        ];
    }

    /** @return array<string, mixed>|null */
    private function checkMonthEnded(): ?array
    {
        if ($this->monthEnd < today()->format(self::DATE_FORMAT)) {
            return null;
        }

        return ['code' => self::CODE_MONTH_NOT_ENDED, 'count' => null, 'message' => sprintf(self::MONTH_NOT_ENDED_MESSAGE_FORMAT, $this->period->getLabel())];
    }

    /** @return array<string, mixed>|null */
    private function checkEarlierMonths(): ?array
    {
        $earliestDate = JournalEntry::where('status', JournalEntry::STATUS_POSTED)->whereDate('entry_date', '<', $this->monthStart)->min('entry_date');

        if ($earliestDate === null) {
            return null;
        }

        $closedKeys = AccountingPeriod::listClosedMonthKeys();
        $openMonth = $this->findFirstOpenMonthWithEntries(CarbonImmutable::parse($earliestDate)->startOfMonth(), $closedKeys);

        if ($openMonth === null) {
            return null;
        }

        return ['code' => self::CODE_EARLIER_MONTH_OPEN, 'count' => null, 'message' => sprintf(self::EARLIER_MONTH_OPEN_MESSAGE_FORMAT, $openMonth->format(AccountingPeriod::LABEL_FORMAT))];
    }

    /** @param  Collection<int, string>  $closedKeys */
    private function findFirstOpenMonthWithEntries(CarbonImmutable $firstMonth, Collection $closedKeys): ?CarbonImmutable
    {
        for ($month = $firstMonth; $month->format(self::DATE_FORMAT) < $this->monthStart; $month = $month->addMonth()) {
            if ($closedKeys->contains($month->format(AccountingPeriod::MONTH_KEY_FORMAT))) {
                continue;
            }

            if ($this->hasPostedEntriesIn($month)) {
                return $month;
            }
        }

        return null;
    }

    private function hasPostedEntriesIn(CarbonImmutable $month): bool
    {
        return JournalEntry::where('status', JournalEntry::STATUS_POSTED)
            ->whereDate('entry_date', '>=', $month->format(self::DATE_FORMAT))
            ->whereDate('entry_date', '<=', $month->endOfMonth()->format(self::DATE_FORMAT))
            ->exists();
    }

    private function countDrafts(): int
    {
        return JournalEntry::where('status', JournalEntry::STATUS_DRAFT)
            ->whereDate('entry_date', '>=', $this->monthStart)
            ->whereDate('entry_date', '<=', $this->monthEnd)
            ->count();
    }

    /** @return array{events: int, vouchers: int} */
    private function countUnpostedEvents(): array
    {
        $monthKeys = (new UnpostedEventFinder)->listEventKeys()
            ->filter(fn (array $eventKey) => $eventKey['date'] >= $this->monthStart && $eventKey['date'] <= $this->monthEnd);
        $voucherCount = $monthKeys->where('type', UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER)->count();

        return ['events' => $monthKeys->count() - $voucherCount, 'vouchers' => $voucherCount];
    }

    private function countUndepositedCloseouts(): int
    {
        return CashierCloseout::verified()
            ->where('is_fully_deposited', false)
            ->whereDate('business_date', '>=', $this->monthStart)
            ->whereDate('business_date', '<=', $this->monthEnd)
            ->count();
    }

    /** @return array<string, mixed>|null */
    private function buildCountItem(string $code, int $count): ?array
    {
        if ($count === 0) {
            return null;
        }

        return ['code' => $code, 'count' => $count, 'message' => sprintf(self::COUNT_MESSAGE_FORMATS[$code], $count)];
    }
}
