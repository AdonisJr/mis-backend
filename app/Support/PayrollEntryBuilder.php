<?php

namespace App\Support;

use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PostingMapping;
use Brick\Math\BigDecimal;

/**
 * Builds the signed per-key lines of a payroll run entry and of a payroll payment entry. Debit is positive.
 * No name or employee number ever reaches a description or reference.
 */
class PayrollEntryBuilder
{
    public const RUN_DESCRIPTION_FORMAT = 'Payroll %s — pay date %s';

    public const PAYMENT_DESCRIPTION_FORMAT = 'Payroll payment %s — %s';

    private const MONEY_SCALE = 2;

    /**
     * The run's lines need their items loaded.
     *
     * @return list<array{purpose: string, debit: string, credit: string}>
     */
    public static function buildRunLines(PayrollRun $run): array
    {
        $signedTotals = [];

        foreach (self::listSignedAmounts($run) as [$purposeKey, $signedAmount]) {
            $signedTotals[$purposeKey] = ($signedTotals[$purposeKey] ?? BigDecimal::zero())->plus($signedAmount);
        }

        $signedLines = [];

        foreach ($signedTotals as $purposeKey => $signedTotal) {
            $signedLines[] = self::buildSignedLine($purposeKey, $signedTotal);
        }

        return array_values(array_filter($signedLines));
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    public static function buildPaymentLines(PayrollPayment $payment): array
    {
        $amount = (string) BigDecimal::of($payment->amount)->toScale(self::MONEY_SCALE);
        $zero = '0.00';

        return [
            ['purpose' => PostingMapping::PURPOSE_SALARIES_PAYABLE, 'debit' => $amount, 'credit' => $zero],
            ['purpose' => PostingMapping::PAYROLL_PAYMENT_SOURCE_KEY, 'debit' => $zero, 'credit' => $amount],
        ];
    }

    /** @return array{entry_date: string, description: string, reference: string|null} */
    public static function buildHeader(PayrollRun|PayrollPayment $record): array
    {
        if ($record instanceof PayrollPayment) {
            $runNumber = $record->run->run_number;
            $paymentDate = $record->payment_date->toDateString();

            return ['entry_date' => $paymentDate, 'description' => sprintf(self::PAYMENT_DESCRIPTION_FORMAT, $runNumber, $paymentDate), 'reference' => $runNumber];
        }

        $payDate = $record->pay_date->toDateString();

        return ['entry_date' => $payDate, 'description' => sprintf(self::RUN_DESCRIPTION_FORMAT, $record->run_number, $payDate), 'reference' => $record->run_number];
    }

    public static function calculateDebitTotal(PayrollRun $run): BigDecimal
    {
        return array_reduce(self::buildRunLines($run), fn (BigDecimal $total, array $line) => $total->plus($line['debit']), BigDecimal::zero());
    }

    /** @return list<array{string, BigDecimal}> */
    private static function listSignedAmounts(PayrollRun $run): array
    {
        $signedAmounts = [];

        foreach ($run->lines as $line) {
            foreach ($line->items as $item) {
                array_push($signedAmounts, ...self::listItemAmounts($item));
            }

            $signedAmounts[] = [PostingMapping::PURPOSE_SALARIES_PAYABLE, BigDecimal::of($line->net_pay)->negated()];
        }

        return $signedAmounts;
    }

    /** @return list<array{string, BigDecimal}> */
    private static function listItemAmounts(PayrollRunItem $item): array
    {
        $amount = BigDecimal::of($item->amount);
        $accountKey = sprintf(PostingMapping::PAYROLL_ACCOUNT_KEY_FORMAT, $item->account_id);

        return match ($item->kind) {
            PayrollRunItem::KIND_EARNING => [[$accountKey, $amount]],
            PayrollRunItem::KIND_ATTENDANCE, PayrollRunItem::KIND_DEDUCTION => [[$accountKey, $amount->negated()]],
            PayrollRunItem::KIND_EMPLOYEE_SHARE => [[PostingMapping::PURPOSE_CONTRIBUTIONS_PAYABLE, $amount->negated()]],
            PayrollRunItem::KIND_EMPLOYER_SHARE => [
                [PostingMapping::PURPOSE_EMPLOYER_CONTRIBUTIONS_EXPENSE, $amount],
                [PostingMapping::PURPOSE_CONTRIBUTIONS_PAYABLE, $amount->negated()],
            ],
            PayrollRunItem::KIND_EMPLOYER_COST => [
                [PostingMapping::PURPOSE_EMPLOYER_CONTRIBUTIONS_EXPENSE, $amount],
                [$accountKey, $amount->negated()],
            ],
            PayrollRunItem::KIND_TAX => [[PostingMapping::PURPOSE_WITHHOLDING_TAX_PAYABLE, $amount->negated()]],
        };
    }

    /** @return array{purpose: string, debit: string, credit: string}|null */
    private static function buildSignedLine(string $purposeKey, BigDecimal $signedTotal): ?array
    {
        if ($signedTotal->isZero()) {
            return null;
        }

        $absolute = (string) $signedTotal->abs()->toScale(self::MONEY_SCALE);
        $zero = '0.00';

        return ['purpose' => $purposeKey, 'debit' => $signedTotal->isPositive() ? $absolute : $zero, 'credit' => $signedTotal->isPositive() ? $zero : $absolute];
    }
}
