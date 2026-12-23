<?php

namespace App\Support;

use App\Models\Assessment;
use App\Models\AssessmentDiscount;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\DisbursementVoucher;
use App\Models\DiscountType;
use App\Models\FeeItem;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentPlan;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PostingMapping;
use App\Models\Student;
use Brick\Math\BigDecimal;

class BillingEntryBuilder
{
    public const ASSESSMENT_DESCRIPTION_FORMAT = 'Assessment — %s, SY %s, %s';

    public const PAYMENT_DESCRIPTION_FORMAT = 'Payment %s — %s';

    public const CLOSEOUT_DESCRIPTION_FORMAT = 'Cash %s — %s, %s';

    public const DEPOSIT_DESCRIPTION_FORMAT = 'Bank deposit %s — slip %s';

    public const COLLECTION_DESCRIPTION_FORMAT = 'Government collection %s — %s';

    public const DISALLOWANCE_DESCRIPTION_FORMAT = 'Government disallowance %s — %s';

    public const VOUCHER_DESCRIPTION_FORMAT = 'Disbursement %s — %s';

    public const SHORT_WORD = 'short';

    public const OVER_WORD = 'over';

    private const MONEY_SCALE = 2;

    private const ENTRY_DATE_COLUMN_BY_MODEL = [
        Payment::class => 'payment_date',
        CashierCloseout::class => 'business_date',
        BankDeposit::class => 'deposit_date',
        GovernmentCollection::class => 'collection_date',
        GovernmentClaimLine::class => 'disallowed_at',
        DisbursementVoucher::class => 'release_date',
        PayrollRun::class => 'pay_date',
        PayrollPayment::class => 'payment_date',
        Assessment::class => 'created_at',
    ];

    private const GROSS_COLUMN_BY_CATEGORY = [
        FeeItem::CATEGORY_TUITION => 'gross_tuition',
        FeeItem::CATEGORY_MISCELLANEOUS => 'gross_miscellaneous',
        FeeItem::CATEGORY_OTHER => 'gross_other',
    ];

    /** An unsaved entry with its header fields; the lines come from buildLines(). */
    public static function buildEntry(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): JournalEntry
    {
        $entry = JournalEntry::buildForSource($record);
        $entry->forceFill(self::buildHeader($record));

        return $entry;
    }

    public static function resolveEntryDate(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): string
    {
        return $record->{self::ENTRY_DATE_COLUMN_BY_MODEL[$record::class]}->toDateString();
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    public static function buildLines(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): array
    {
        $purposeLines = match ($record::class) {
            Payment::class => self::buildPaymentLines($record),
            CashierCloseout::class => self::buildCloseoutLines($record),
            BankDeposit::class => self::buildDepositLines($record),
            GovernmentCollection::class => self::buildCollectionLines($record),
            GovernmentClaimLine::class => self::buildDisallowanceLines($record),
            DisbursementVoucher::class => self::buildVoucherLines($record),
            PayrollRun::class => PayrollEntryBuilder::buildRunLines($record),
            PayrollPayment::class => PayrollEntryBuilder::buildPaymentLines($record),
            default => self::buildAssessmentLines($record),
        };

        return array_values(array_filter($purposeLines, fn (array $line) => ! BigDecimal::of($line['debit'])->plus($line['credit'])->isZero()));
    }

    /** @return array{entry_date: string, description: string, reference: string|null} */
    private static function buildHeader(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): array
    {
        return match ($record::class) {
            Payment::class => ['entry_date' => self::resolveEntryDate($record), 'description' => self::buildPaymentDescription($record), 'reference' => $record->ar_number],
            CashierCloseout::class => ['entry_date' => self::resolveEntryDate($record), 'description' => self::buildCloseoutDescription($record), 'reference' => null],
            BankDeposit::class => ['entry_date' => self::resolveEntryDate($record), 'description' => self::buildDepositDescription($record), 'reference' => $record->deposit_number],
            GovernmentCollection::class => ['entry_date' => self::resolveEntryDate($record), 'description' => self::buildCollectionDescription($record), 'reference' => $record->reference_no],
            GovernmentClaimLine::class => ['entry_date' => self::resolveEntryDate($record), 'description' => self::buildDisallowanceDescription($record), 'reference' => $record->claim->claim_number],
            DisbursementVoucher::class => ['entry_date' => self::resolveEntryDate($record), 'description' => sprintf(self::VOUCHER_DESCRIPTION_FORMAT, $record->voucher_number, $record->payee->name), 'reference' => $record->voucher_number],
            PayrollRun::class, PayrollPayment::class => PayrollEntryBuilder::buildHeader($record),
            default => ['entry_date' => self::resolveEntryDate($record), 'description' => self::buildAssessmentDescription($record), 'reference' => null],
        };
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    private static function buildAssessmentLines(Assessment $assessment): array
    {
        $isDiscountAdjustment = $assessment->adjustment_kind === PaymentPlan::KIND_DISCOUNT;
        $isSurchargeAdjustment = $assessment->adjustment_kind === PaymentPlan::KIND_SURCHARGE;
        $debitLines = [
            self::buildDebitLine(PostingMapping::PURPOSE_AR_STUDENTS, BigDecimal::of($assessment->net_total)),
            self::buildDebitLine(PostingMapping::PURPOSE_SCHOOL_DISCOUNTS, self::sumDiscounts($assessment, DiscountType::SOURCE_SCHOOL)),
            self::buildDebitLine(PostingMapping::PURPOSE_RECEIVABLE_GOVERNMENT, self::sumDiscounts($assessment, DiscountType::SOURCE_GOVERNMENT)),
            self::buildDebitLine(PostingMapping::PURPOSE_CASH_PAYMENT_DISCOUNT, $isDiscountAdjustment ? BigDecimal::of($assessment->adjustment_amount) : BigDecimal::zero()),
        ];
        $creditLines = array_map(
            fn (string $category) => self::buildCreditLine(PostingMapping::REVENUE_PURPOSE_BY_CATEGORY[$category], BigDecimal::of($assessment->{self::GROSS_COLUMN_BY_CATEGORY[$category]})),
            FeeItem::CATEGORIES,
        );
        $creditLines[] = self::buildCreditLine(PostingMapping::PURPOSE_INSTALLMENT_SURCHARGE, $isSurchargeAdjustment ? BigDecimal::of($assessment->adjustment_amount) : BigDecimal::zero());

        return [...$debitLines, ...$creditLines];
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    private static function buildPaymentLines(Payment $payment): array
    {
        $amount = BigDecimal::of($payment->amount);

        return [
            self::buildDebitLine(PostingMapping::CASH_PURPOSE_BY_METHOD[$payment->method], $amount),
            self::buildCreditLine(PostingMapping::PURPOSE_AR_STUDENTS, $amount),
        ];
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    private static function buildCloseoutLines(CashierCloseout $closeout): array
    {
        $amount = BigDecimal::of($closeout->over_short)->abs();

        if (BigDecimal::of($closeout->over_short)->isNegative()) {
            return [self::buildDebitLine(PostingMapping::PURPOSE_CASH_SHORT_OVER, $amount), self::buildCreditLine(PostingMapping::PURPOSE_CASH_CASH, $amount)];
        }

        return [self::buildDebitLine(PostingMapping::PURPOSE_CASH_CASH, $amount), self::buildCreditLine(PostingMapping::PURPOSE_CASH_SHORT_OVER, $amount)];
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    private static function buildDepositLines(BankDeposit $deposit): array
    {
        $amount = BigDecimal::of($deposit->amount);

        return [self::buildDebitLine(PostingMapping::PURPOSE_CASH_IN_BANK, $amount), self::buildCreditLine(PostingMapping::PURPOSE_CASH_CASH, $amount)];
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    private static function buildCollectionLines(GovernmentCollection $collection): array
    {
        $amount = BigDecimal::of($collection->amount);

        return [self::buildDebitLine(PostingMapping::PURPOSE_CASH_IN_BANK, $amount), self::buildCreditLine(PostingMapping::PURPOSE_RECEIVABLE_GOVERNMENT, $amount)];
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    private static function buildDisallowanceLines(GovernmentClaimLine $line): array
    {
        $amount = BigDecimal::of($line->claimed_amount);

        return [self::buildDebitLine(PostingMapping::PURPOSE_GOVERNMENT_DISALLOWANCE, $amount), self::buildCreditLine(PostingMapping::PURPOSE_RECEIVABLE_GOVERNMENT, $amount)];
    }

    /** @return list<array{purpose: string, debit: string, credit: string}> */
    private static function buildVoucherLines(DisbursementVoucher $voucher): array
    {
        $debitLines = $voucher->lines->map(fn ($line) => self::buildDebitLine(sprintf(PostingMapping::VOUCHER_LINE_KEY_FORMAT, $line->id), BigDecimal::of($line->amount)))->all();

        return [
            ...$debitLines,
            self::buildCreditLine(PostingMapping::PURPOSE_WITHHOLDING_TAX_PAYABLE, BigDecimal::of($voucher->withholding_tax_amount)),
            self::buildCreditLine(PostingMapping::VOUCHER_SOURCE_KEY, $voucher->calculateNetAmount()),
        ];
    }

    /** @return array{purpose: string, debit: string, credit: string} */
    private static function buildDebitLine(string $purpose, BigDecimal $amount): array
    {
        return ['purpose' => $purpose, 'debit' => (string) $amount->toScale(self::MONEY_SCALE), 'credit' => '0.00'];
    }

    /** @return array{purpose: string, debit: string, credit: string} */
    private static function buildCreditLine(string $purpose, BigDecimal $amount): array
    {
        return ['purpose' => $purpose, 'debit' => '0.00', 'credit' => (string) $amount->toScale(self::MONEY_SCALE)];
    }

    private static function sumDiscounts(Assessment $assessment, string $source): BigDecimal
    {
        $appliedAmounts = $assessment->discounts
            ->filter(fn (AssessmentDiscount $discount) => $discount->source === $source)
            ->pluck('applied_amount');

        return PaymentAllocation::sumAmounts($appliedAmounts);
    }

    private static function buildAssessmentDescription(Assessment $assessment): string
    {
        return sprintf(self::ASSESSMENT_DESCRIPTION_FORMAT, self::formatStudentName($assessment->student), $assessment->schoolYear->name, $assessment->gradeLevel->name);
    }

    private static function buildPaymentDescription(Payment $payment): string
    {
        return sprintf(self::PAYMENT_DESCRIPTION_FORMAT, $payment->ar_number, self::formatStudentName($payment->student));
    }

    private static function buildCloseoutDescription(CashierCloseout $closeout): string
    {
        $word = BigDecimal::of($closeout->over_short)->isNegative() ? self::SHORT_WORD : self::OVER_WORD;

        return sprintf(self::CLOSEOUT_DESCRIPTION_FORMAT, $word, $closeout->cashier->name, $closeout->business_date->toDateString());
    }

    private static function buildDepositDescription(BankDeposit $deposit): string
    {
        return sprintf(self::DEPOSIT_DESCRIPTION_FORMAT, $deposit->deposit_number, $deposit->slip_reference);
    }

    private static function buildCollectionDescription(GovernmentCollection $collection): string
    {
        return sprintf(self::COLLECTION_DESCRIPTION_FORMAT, $collection->claim->claim_number, $collection->reference_no);
    }

    private static function buildDisallowanceDescription(GovernmentClaimLine $line): string
    {
        return sprintf(self::DISALLOWANCE_DESCRIPTION_FORMAT, $line->claim->claim_number, self::formatStudentName($line->student));
    }

    private static function formatStudentName(Student $student): string
    {
        return $student->first_name.' '.$student->last_name;
    }
}
