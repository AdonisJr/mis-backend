<?php

namespace App\Models;

use App\Support\PaymentAllocation;
use Brick\Math\BigDecimal;
use Database\Factories\DisbursementVoucherFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DisbursementVoucher extends Model
{
    /** @use HasFactory<DisbursementVoucherFactory> */
    use HasFactory;

    public const NUMBER_FORMAT = 'DV-%06d';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_RELEASED = 'released';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_APPROVED, self::STATUS_RELEASED, self::STATUS_CANCELLED, self::STATUS_VOIDED];

    public const CANCELLABLE_STATUSES = [self::STATUS_DRAFT, self::STATUS_APPROVED];

    public const REGISTER_STATUSES = [self::STATUS_RELEASED, self::STATUS_VOIDED];

    public const METHOD_CHECK = 'check';

    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    public const METHOD_CASH = 'cash';

    public const METHODS = [self::METHOD_CHECK, self::METHOD_BANK_TRANSFER, self::METHOD_CASH];

    public const SOURCE_PURPOSE_BY_METHOD = [
        self::METHOD_CHECK => PostingMapping::PURPOSE_CASH_IN_BANK,
        self::METHOD_BANK_TRANSFER => PostingMapping::PURPOSE_CASH_IN_BANK,
        self::METHOD_CASH => PostingMapping::PURPOSE_CASH_CASH,
    ];

    public const LINE_ACCOUNT_TYPES = [Account::TYPE_EXPENSE, Account::TYPE_ASSET, Account::TYPE_LIABILITY];

    public const MAX_LINES = 50;

    public const TRANSACTION_ATTEMPTS = 3;

    public const ROW_RELATIONS = ['payee', 'sourceAccount', 'lines'];

    public const DETAIL_RELATIONS = ['payee', 'sourceAccount', 'lines.account', 'preparer', 'approver', 'releaser', 'canceller', 'voider'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['payee_id', 'voucher_date', 'particulars', 'reference_no', 'payment_method', 'source_account_id', 'withholding_tax_amount', 'atc_code'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => self::STATUS_DRAFT, 'withholding_tax_amount' => '0.00'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'voucher_date' => 'date',
            'check_date' => 'date',
            'release_date' => 'date',
            'approved_at' => 'datetime',
            'released_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'voided_at' => 'datetime',
            'withholding_tax_amount' => 'decimal:2',
            'payee_id' => 'integer',
            'source_account_id' => 'integer',
            'prepared_by' => 'integer',
            'approved_by' => 'integer',
            'released_by' => 'integer',
            'cancelled_by' => 'integer',
            'voided_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Payee, $this> */
    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'source_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return HasMany<DisbursementVoucherLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(DisbursementVoucherLine::class, 'disbursement_voucher_id')->orderBy('id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isReleased(): bool
    {
        return $this->status === self::STATUS_RELEASED;
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, self::CANCELLABLE_STATUSES, true);
    }

    public function calculateGrossAmount(): BigDecimal
    {
        return PaymentAllocation::sumAmounts($this->lines->pluck('amount'));
    }

    public function calculateNetAmount(): BigDecimal
    {
        return $this->calculateGrossAmount()->minus($this->withholding_tax_amount);
    }

    public static function lockForWrite(int $id): self
    {
        return self::query()->lockForUpdate()->findOrFail($id);
    }
}
