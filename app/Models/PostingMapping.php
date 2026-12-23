<?php

namespace App\Models;

use Database\Factories\PostingMappingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class PostingMapping extends Model
{
    /** @use HasFactory<PostingMappingFactory> */
    use HasFactory;

    public const PURPOSE_AR_STUDENTS = 'ar_students';

    public const PURPOSE_RECEIVABLE_GOVERNMENT = 'receivable_government';

    public const PURPOSE_REVENUE_TUITION = 'revenue_tuition';

    public const PURPOSE_REVENUE_MISCELLANEOUS = 'revenue_miscellaneous';

    public const PURPOSE_REVENUE_OTHER = 'revenue_other';

    public const PURPOSE_INSTALLMENT_SURCHARGE = 'installment_surcharge';

    public const PURPOSE_SCHOOL_DISCOUNTS = 'school_discounts';

    public const PURPOSE_CASH_PAYMENT_DISCOUNT = 'cash_payment_discount';

    public const PURPOSE_CASH_CASH = 'cash_cash';

    public const PURPOSE_CASH_CHECK = 'cash_check';

    public const PURPOSE_CASH_E_WALLET = 'cash_e_wallet';

    public const PURPOSE_CASH_BANK_TRANSFER = 'cash_bank_transfer';

    public const PURPOSE_CASH_SHORT_OVER = 'cash_short_over';

    public const PURPOSE_CASH_IN_BANK = 'cash_in_bank';

    public const PURPOSE_GOVERNMENT_DISALLOWANCE = 'government_disallowance';

    public const PURPOSE_WITHHOLDING_TAX_PAYABLE = 'withholding_tax_payable';

    public const PURPOSE_RETAINED_EARNINGS = 'retained_earnings';

    public const PURPOSE_SALARIES_PAYABLE = 'salaries_payable';

    public const PURPOSE_CONTRIBUTIONS_PAYABLE = 'contributions_payable';

    public const PURPOSE_EMPLOYER_CONTRIBUTIONS_EXPENSE = 'employer_contributions_expense';

    public const VOUCHER_SOURCE_KEY = 'voucher_source';

    public const VOUCHER_LINE_KEY_FORMAT = 'voucher_line_%d';

    public const PAYROLL_ACCOUNT_KEY_FORMAT = 'payroll_account_%d';

    public const PAYROLL_PAYMENT_SOURCE_KEY = 'payroll_payment_source';

    public const GROUP_RECEIVABLES = 'receivables';

    public const GROUP_REVENUE = 'revenue';

    public const GROUP_DISCOUNTS_ADJUSTMENTS = 'discounts_adjustments';

    public const GROUP_CASH = 'cash';

    public const GROUP_PAYROLL = 'payroll';

    public const TRANSACTION_ATTEMPTS = 3;

    public const CATALOG = [
        self::PURPOSE_AR_STUDENTS => ['label' => 'AR – Students', 'group' => self::GROUP_RECEIVABLES, 'account_type' => Account::TYPE_ASSET],
        self::PURPOSE_RECEIVABLE_GOVERNMENT => ['label' => 'Receivable – Government', 'group' => self::GROUP_RECEIVABLES, 'account_type' => Account::TYPE_ASSET],
        self::PURPOSE_REVENUE_TUITION => ['label' => 'Tuition revenue', 'group' => self::GROUP_REVENUE, 'account_type' => Account::TYPE_REVENUE],
        self::PURPOSE_REVENUE_MISCELLANEOUS => ['label' => 'Miscellaneous fees revenue', 'group' => self::GROUP_REVENUE, 'account_type' => Account::TYPE_REVENUE],
        self::PURPOSE_REVENUE_OTHER => ['label' => 'Other fees revenue', 'group' => self::GROUP_REVENUE, 'account_type' => Account::TYPE_REVENUE],
        self::PURPOSE_INSTALLMENT_SURCHARGE => ['label' => 'Installment surcharge', 'group' => self::GROUP_DISCOUNTS_ADJUSTMENTS, 'account_type' => Account::TYPE_REVENUE],
        self::PURPOSE_SCHOOL_DISCOUNTS => ['label' => 'School discounts', 'group' => self::GROUP_DISCOUNTS_ADJUSTMENTS, 'account_type' => Account::TYPE_REVENUE],
        self::PURPOSE_CASH_PAYMENT_DISCOUNT => ['label' => 'Cash payment discount', 'group' => self::GROUP_DISCOUNTS_ADJUSTMENTS, 'account_type' => Account::TYPE_REVENUE],
        self::PURPOSE_CASH_CASH => ['label' => 'Cash – Cash', 'group' => self::GROUP_CASH, 'account_type' => Account::TYPE_ASSET],
        self::PURPOSE_CASH_CHECK => ['label' => 'Cash – Check', 'group' => self::GROUP_CASH, 'account_type' => Account::TYPE_ASSET],
        self::PURPOSE_CASH_E_WALLET => ['label' => 'Cash – E-wallet', 'group' => self::GROUP_CASH, 'account_type' => Account::TYPE_ASSET],
        self::PURPOSE_CASH_BANK_TRANSFER => ['label' => 'Cash – Bank transfer', 'group' => self::GROUP_CASH, 'account_type' => Account::TYPE_ASSET],
        self::PURPOSE_CASH_SHORT_OVER => ['label' => 'Cash short and over', 'group' => self::GROUP_CASH, 'account_type' => Account::TYPE_EXPENSE],
        self::PURPOSE_CASH_IN_BANK => ['label' => 'Cash in bank (deposits)', 'group' => self::GROUP_CASH, 'account_type' => Account::TYPE_ASSET],
        self::PURPOSE_GOVERNMENT_DISALLOWANCE => ['label' => 'Government subsidy disallowance', 'group' => self::GROUP_RECEIVABLES, 'account_type' => Account::TYPE_EXPENSE],
        self::PURPOSE_WITHHOLDING_TAX_PAYABLE => ['label' => 'Withholding taxes payable', 'group' => self::GROUP_CASH, 'account_type' => Account::TYPE_LIABILITY],
        self::PURPOSE_RETAINED_EARNINGS => ['label' => 'Retained earnings (year-end close)', 'group' => self::GROUP_DISCOUNTS_ADJUSTMENTS, 'account_type' => Account::TYPE_EQUITY],
        self::PURPOSE_SALARIES_PAYABLE => ['label' => 'Salaries payable', 'group' => self::GROUP_PAYROLL, 'account_type' => Account::TYPE_LIABILITY],
        self::PURPOSE_CONTRIBUTIONS_PAYABLE => ['label' => 'SSS, PhilHealth and Pag-IBIG payable', 'group' => self::GROUP_PAYROLL, 'account_type' => Account::TYPE_LIABILITY],
        self::PURPOSE_EMPLOYER_CONTRIBUTIONS_EXPENSE => ['label' => 'Employer contributions expense', 'group' => self::GROUP_PAYROLL, 'account_type' => Account::TYPE_EXPENSE],
    ];

    public const PURPOSES = [
        self::PURPOSE_AR_STUDENTS,
        self::PURPOSE_RECEIVABLE_GOVERNMENT,
        self::PURPOSE_REVENUE_TUITION,
        self::PURPOSE_REVENUE_MISCELLANEOUS,
        self::PURPOSE_REVENUE_OTHER,
        self::PURPOSE_INSTALLMENT_SURCHARGE,
        self::PURPOSE_SCHOOL_DISCOUNTS,
        self::PURPOSE_CASH_PAYMENT_DISCOUNT,
        self::PURPOSE_CASH_CASH,
        self::PURPOSE_CASH_CHECK,
        self::PURPOSE_CASH_E_WALLET,
        self::PURPOSE_CASH_BANK_TRANSFER,
        self::PURPOSE_CASH_SHORT_OVER,
        self::PURPOSE_CASH_IN_BANK,
        self::PURPOSE_GOVERNMENT_DISALLOWANCE,
        self::PURPOSE_WITHHOLDING_TAX_PAYABLE,
        self::PURPOSE_RETAINED_EARNINGS,
        self::PURPOSE_SALARIES_PAYABLE,
        self::PURPOSE_CONTRIBUTIONS_PAYABLE,
        self::PURPOSE_EMPLOYER_CONTRIBUTIONS_EXPENSE,
    ];

    public const REVENUE_PURPOSE_BY_CATEGORY = [
        FeeItem::CATEGORY_TUITION => self::PURPOSE_REVENUE_TUITION,
        FeeItem::CATEGORY_MISCELLANEOUS => self::PURPOSE_REVENUE_MISCELLANEOUS,
        FeeItem::CATEGORY_OTHER => self::PURPOSE_REVENUE_OTHER,
    ];

    public const CASH_PURPOSE_BY_METHOD = [
        Payment::METHOD_CASH => self::PURPOSE_CASH_CASH,
        Payment::METHOD_CHECK => self::PURPOSE_CASH_CHECK,
        Payment::METHOD_E_WALLET => self::PURPOSE_CASH_E_WALLET,
        Payment::METHOD_BANK_TRANSFER => self::PURPOSE_CASH_BANK_TRANSFER,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['purpose', 'account_id'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return Collection<string, Account> */
    public static function loadAccountsByPurpose(): Collection
    {
        return self::with('account')->get()->mapWithKeys(fn (self $mapping) => [$mapping->purpose => $mapping->account]);
    }

    /**
     * A bank deposit or a government collection posts to its own bank account instead of the mapped one;
     * a disbursement voucher adds its source account and one account key per line;
     * a payroll run adds one account key per item account, and a payroll payment its bank account.
     *
     * @param  Collection<string, Account|null>  $accountsByPurpose
     * @return Collection<string, Account|null>
     */
    public static function applyRecordAccounts(Collection $accountsByPurpose, Model $record): Collection
    {
        if ($record instanceof DisbursementVoucher) {
            return self::buildVoucherAccounts($accountsByPurpose, $record);
        }

        if ($record instanceof PayrollRun) {
            return self::buildPayrollRunAccounts($accountsByPurpose, $record);
        }

        if ($record instanceof PayrollPayment) {
            return collect($accountsByPurpose->all())->put(self::PAYROLL_PAYMENT_SOURCE_KEY, $record->bankAccount);
        }

        if (! $record instanceof BankDeposit && ! $record instanceof GovernmentCollection) {
            return $accountsByPurpose;
        }

        // collect(): an Eloquent collection would merge by model key and drop the purpose keys
        return collect($accountsByPurpose->all())->put(self::PURPOSE_CASH_IN_BANK, $record->bankAccount);
    }

    /**
     * @param  Collection<string, Account|null>  $accountsByPurpose
     * @return Collection<string, Account|null>
     */
    private static function buildVoucherAccounts(Collection $accountsByPurpose, DisbursementVoucher $voucher): Collection
    {
        // collect(): an Eloquent collection would merge by model key and drop the purpose keys
        $voucherAccounts = collect($accountsByPurpose->all())->put(self::VOUCHER_SOURCE_KEY, $voucher->sourceAccount);

        foreach ($voucher->lines as $line) {
            $voucherAccounts->put(sprintf(self::VOUCHER_LINE_KEY_FORMAT, $line->id), $line->account);
        }

        return $voucherAccounts;
    }

    /**
     * @param  Collection<string, Account|null>  $accountsByPurpose
     * @return Collection<string, Account|null>
     */
    private static function buildPayrollRunAccounts(Collection $accountsByPurpose, PayrollRun $run): Collection
    {
        // collect(): an Eloquent collection would merge by model key and drop the purpose keys
        $payrollAccounts = collect($accountsByPurpose->all());
        $accountIds = $run->lines->flatMap(fn (PayrollRunLine $line) => $line->items->pluck('account_id'))->unique()->values();
        $accountsById = Account::whereIn('id', $accountIds)->get()->keyBy('id');

        foreach ($accountIds as $accountId) {
            $payrollAccounts->put(sprintf(self::PAYROLL_ACCOUNT_KEY_FORMAT, $accountId), $accountsById->get($accountId));
        }

        return $payrollAccounts;
    }

    /** @return list<array<string, mixed>> */
    public static function buildCatalogRows(): array
    {
        $accountsByPurpose = self::loadAccountsByPurpose();

        return array_map(
            fn (string $purpose) => ['purpose' => $purpose, ...self::CATALOG[$purpose], 'account' => $accountsByPurpose->get($purpose)],
            self::PURPOSES,
        );
    }
}
