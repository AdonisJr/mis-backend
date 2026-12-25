<?php

namespace App\Models;

use Database\Factories\PayItemTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayItemType extends Model
{
    /** @use HasFactory<PayItemTypeFactory> */
    use HasFactory;

    public const KIND_EARNING = 'earning';

    public const KIND_DEDUCTION = 'deduction';

    public const KINDS = [self::KIND_EARNING, self::KIND_DEDUCTION];

    public const TAXABLE_YES = 'yes';

    public const TAXABLE_NO = 'no';

    public const TAXABLE_DE_MINIMIS = 'de_minimis';

    public const TAXABLE_OPTIONS = [self::TAXABLE_YES, self::TAXABLE_NO, self::TAXABLE_DE_MINIMIS];

    public const CODE_BASIC = 'BASIC';

    public const CODE_ABSENCES = 'ABSENCES';

    public const CODE_TARDINESS = 'TARDINESS';

    public const CODE_SSS_LOAN = 'SSS_LOAN';

    public const CODE_PAGIBIG_LOAN = 'PAGIBIG_LOAN';

    public const CODE_THIRTEENTH_MONTH = 'THIRTEENTH_MONTH';

    public const CODE_THIRTEENTH_TAXABLE = 'THIRTEENTH_TAXABLE';

    public const CODE_LEAVE_CONVERSION = 'LEAVE_CONVERSION';

    public const CODE_TAX_REFUND = 'TAX_REFUND';

    public const CODE_BENEFIT_PREMIUM = 'BENEFIT_PREMIUM';

    public const THIRTEENTH_MONTH_CODES = [self::CODE_THIRTEENTH_MONTH, self::CODE_THIRTEENTH_TAXABLE];

    public const YEAR_END_CODES = [self::CODE_THIRTEENTH_MONTH, self::CODE_THIRTEENTH_TAXABLE, self::CODE_LEAVE_CONVERSION, self::CODE_TAX_REFUND];

    public const REMITTED_LOAN_CODES = [self::CODE_SSS_LOAN, self::CODE_PAGIBIG_LOAN];

    public const LOAN_INELIGIBLE_CODES = [self::CODE_BASIC, self::CODE_ABSENCES, self::CODE_TARDINESS, self::CODE_BENEFIT_PREMIUM];

    public const ACCOUNT_TYPES_BY_KIND = [
        self::KIND_EARNING => [Account::TYPE_EXPENSE],
        self::KIND_DEDUCTION => [Account::TYPE_LIABILITY, Account::TYPE_ASSET],
    ];

    public const FLAG_ATTRIBUTES = ['is_thirteenth_month_basic', 'is_sss_base', 'is_philhealth_base', 'is_pagibig_base'];

    public const RECURRING_FLAG_ATTRIBUTE = 'recurring_items_exists';

    public const LOANS_FLAG_ATTRIBUTE = 'loans_exists';

    public const RUN_ITEMS_FLAG_ATTRIBUTE = 'payroll_run_items_exists';

    public const RUN_ADJUSTMENTS_FLAG_ATTRIBUTE = 'payroll_run_adjustments_exists';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'kind', 'code', 'name', 'taxable',
        'is_thirteenth_month_basic', 'is_sss_base', 'is_philhealth_base', 'is_pagibig_base',
        'account_id',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_thirteenth_month_basic' => false,
        'is_sss_base' => false,
        'is_philhealth_base' => false,
        'is_pagibig_base' => false,
        'is_system' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_thirteenth_month_basic' => 'boolean',
            'is_sss_base' => 'boolean',
            'is_philhealth_base' => 'boolean',
            'is_pagibig_base' => 'boolean',
            'is_system' => 'boolean',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<EmployeeRecurringItem, $this> */
    public function recurringItems(): HasMany
    {
        return $this->hasMany(EmployeeRecurringItem::class);
    }

    /** @return HasMany<EmployeeLoan, $this> */
    public function loans(): HasMany
    {
        return $this->hasMany(EmployeeLoan::class);
    }

    /** @return HasMany<PayrollRunItem, $this> */
    public function payrollRunItems(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class);
    }

    /** @return HasMany<PayrollRunAdjustment, $this> */
    public function payrollRunAdjustments(): HasMany
    {
        return $this->hasMany(PayrollRunAdjustment::class);
    }

    /** @param Builder<PayItemType> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    /** @param Builder<PayItemType> $query */
    public function scopeWithSameCode(Builder $query, string $code): void
    {
        $query->whereRaw('LOWER(code) = LOWER(?)', [$code]);
    }

    public static function findByCode(string $code): ?self
    {
        return self::query()->where('code', $code)->first();
    }

    public function isLoanEligible(): bool
    {
        if ($this->kind !== self::KIND_DEDUCTION || in_array($this->code, self::LOAN_INELIGIBLE_CODES, true)) {
            return false;
        }

        foreach (self::FLAG_ATTRIBUTES as $flagAttribute) {
            if ($this->{$flagAttribute}) {
                return false;
            }
        }

        return true;
    }

    public function isUsed(): bool
    {
        // the list preloads the flags with withExists, so a list needs no query per row
        if (array_key_exists(self::RECURRING_FLAG_ATTRIBUTE, $this->attributes) && array_key_exists(self::RUN_ADJUSTMENTS_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::RECURRING_FLAG_ATTRIBUTE]
                || (bool) $this->attributes[self::LOANS_FLAG_ATTRIBUTE]
                || (bool) $this->attributes[self::RUN_ITEMS_FLAG_ATTRIBUTE]
                || (bool) $this->attributes[self::RUN_ADJUSTMENTS_FLAG_ATTRIBUTE];
        }

        return $this->recurringItems()->exists() || $this->loans()->exists() || $this->payrollRunItems()->exists() || $this->payrollRunAdjustments()->exists();
    }
}
