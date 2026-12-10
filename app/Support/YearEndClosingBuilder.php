<?php

namespace App\Support;

use App\Models\Account;
use App\Models\PostingMapping;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The lines that zero a year's revenue and expense accounts into retained earnings. */
class YearEndClosingBuilder
{
    private const STATEMENT_TYPES = [Account::TYPE_REVENUE, Account::TYPE_EXPENSE];

    private const DIGEST_ROW_FORMAT = '%d:%s:%s';

    /** @var Collection<int, Account>|null */
    private ?Collection $accounts = null;

    /** @var Collection<int, BigDecimal>|null */
    private ?Collection $netDebits = null;

    public function __construct(private readonly int $year) {}

    /** @return array{net_income: string, retained_earnings_account: array<string, mixed>|null, lines: list<array<string, mixed>>} */
    public function build(): array
    {
        $retainedEarnings = PostingMapping::loadAccountsByPurpose()->get(PostingMapping::PURPOSE_RETAINED_EARNINGS);
        $netIncome = AccountBalanceCalculator::calculateNetIncome($this->loadAccounts(), $this->loadNetDebits());
        $lines = $this->buildStatementLines();

        if ($retainedEarnings !== null && ! $netIncome->isZero()) {
            $lines[] = $this->buildLine($retainedEarnings, $netIncome);
        }

        return [
            'net_income' => AccountBalanceCalculator::formatAmount($netIncome),
            'retained_earnings_account' => $retainedEarnings === null ? null : $this->buildAccountSummary($retainedEarnings),
            'lines' => $lines,
        ];
    }

    public function hasBalances(): bool
    {
        return $this->buildStatementLines() !== [];
    }

    /** @param  list<array<string, mixed>>  $lines */
    public static function buildDigest(array $lines): string
    {
        $rows = array_map(fn (array $line) => sprintf(self::DIGEST_ROW_FORMAT, $line['account']['id'], $line['debit'], $line['credit']), $lines);
        sort($rows);

        return sha1(implode('|', $rows));
    }

    /** @return list<array<string, mixed>> */
    private function buildStatementLines(): array
    {
        $lines = [];

        foreach ($this->loadAccounts() as $account) {
            $netDebit = $this->loadNetDebits()->get($account->id, BigDecimal::zero());

            if (! $netDebit->isZero()) {
                $lines[] = $this->buildLine($account, $netDebit);
            }
        }

        return $lines;
    }

    /** A positive amount lands on the credit side: a net debit is closed by a credit, and positive net income is credited to retained earnings. */
    private function buildLine(Account $account, BigDecimal $netDebit): array
    {
        $isCredit = $netDebit->isPositive();
        $amount = AccountBalanceCalculator::formatAmount($netDebit->abs());
        $zero = AccountBalanceCalculator::formatAmount(BigDecimal::zero());

        return [
            'account' => $this->buildAccountSummary($account),
            'debit' => $isCredit ? $zero : $amount,
            'credit' => $isCredit ? $amount : $zero,
        ];
    }

    /** @return array{id: int, code: string, name: string} */
    private function buildAccountSummary(Account $account): array
    {
        return ['id' => $account->id, 'code' => $account->code, 'name' => $account->name];
    }

    /** @return Collection<int, Account> */
    private function loadAccounts(): Collection
    {
        return $this->accounts ??= Account::whereIn('type', self::STATEMENT_TYPES)->orderBy('code')->get();
    }

    /** @return Collection<int, BigDecimal> */
    private function loadNetDebits(): Collection
    {
        return $this->netDebits ??= AccountBalanceCalculator::sumNetDebitsWithoutClosing($this->year.'-01-01', $this->year.'-12-31');
    }
}
