<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\LeaveTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveType extends Model
{
    /** @use HasFactory<LeaveTypeFactory> */
    use HasFactory;

    public const ACCRUAL_NONE = 'none';

    public const ACCRUAL_YEARLY = 'yearly';

    public const ACCRUAL_MONTHLY = 'monthly';

    public const ACCRUAL_METHODS = [self::ACCRUAL_NONE, self::ACCRUAL_YEARLY, self::ACCRUAL_MONTHLY];

    public const BALANCE_FLAG_ATTRIBUTE = 'balances_exists';

    public const REQUEST_FLAG_ATTRIBUTE = 'requests_exists';

    public const TRANSACTION_ATTEMPTS = 3;

    public const ACCRUAL_RULE_COLUMNS = ['accrual_method', 'accrual_days', 'accrual_cap_days'];

    public const SEX_MESSAGE = 'This leave type is only for %s employees.';

    public const EMPLOYMENT_TYPE_MESSAGE = 'This leave type is not available for the employee\'s employment type.';

    public const SERVICE_MESSAGE = 'This leave type needs at least %d months of service on the start date.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'is_paid',
        'is_cash_convertible',
        'is_half_day_allowed',
        'requires_confirmation',
        'eligible_sex',
        'eligible_employment_types',
        'min_service_months',
        'accrual_method',
        'accrual_days',
        'accrual_cap_days',
        'is_carry_over_allowed',
        'carry_over_max_days',
        'carry_over_expiry_months',
        'max_days_per_request',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_cash_convertible' => false,
        'is_active' => true,
        'is_statutory' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_paid' => 'boolean',
            'is_cash_convertible' => 'boolean',
            'is_half_day_allowed' => 'boolean',
            'requires_confirmation' => 'boolean',
            'eligible_employment_types' => 'array',
            'min_service_months' => 'integer',
            'accrual_days' => 'decimal:2',
            'accrual_cap_days' => 'decimal:2',
            'accrual_starts_on' => 'date:Y-m-d',
            'accrued_through' => 'date:Y-m-d',
            'is_carry_over_allowed' => 'boolean',
            'carry_over_max_days' => 'decimal:2',
            'carry_over_expiry_months' => 'integer',
            'max_days_per_request' => 'decimal:2',
            'is_active' => 'boolean',
            'is_statutory' => 'boolean',
        ];
    }

    /** @return HasMany<LeaveBalance, $this> */
    public function balances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class);
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function requests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /** @param Builder<LeaveType> $query */
    public function scopeWithSameCode(Builder $query, string $code): void
    {
        $query->whereRaw('LOWER(code) = LOWER(?)', [$code]);
    }

    /** @param Builder<LeaveType> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    // balance-based leave is paid with no per-request limit; the rest has no balance (D19)
    public function isBalanceBased(): bool
    {
        return $this->is_paid && $this->max_days_per_request === null;
    }

    public function isPerOccurrence(): bool
    {
        return $this->max_days_per_request !== null;
    }

    // the daily run credits only active balance-based types that need no per-request confirmation
    public function isAccruing(): bool
    {
        return $this->is_active && $this->isBalanceBased() && ! $this->requires_confirmation && $this->accrual_method !== self::ACCRUAL_NONE;
    }

    public function isUsed(): bool
    {
        // the list preloads both flags with withExists, so a list needs no query per row
        if (array_key_exists(self::BALANCE_FLAG_ATTRIBUTE, $this->attributes) && array_key_exists(self::REQUEST_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::BALANCE_FLAG_ATTRIBUTE] || (bool) $this->attributes[self::REQUEST_FLAG_ATTRIBUTE];
        }

        return $this->balances()->exists() || $this->requests()->exists();
    }

    // sex first, then employment type, then service; read as the employee is now, since no history exists
    public function findIneligibilityMessage(Employee $employee, CarbonInterface $date): ?string
    {
        if ($this->eligible_sex !== null && $employee->sex !== $this->eligible_sex) {
            return sprintf(self::SEX_MESSAGE, $this->eligible_sex);
        }

        if (! empty($this->eligible_employment_types) && ! in_array($employee->employment_type, $this->eligible_employment_types, true)) {
            return self::EMPLOYMENT_TYPE_MESSAGE;
        }

        return $this->hasEnoughService($employee, $date) ? null : sprintf(self::SERVICE_MESSAGE, $this->min_service_months);
    }

    public function isEligible(Employee $employee, CarbonInterface $date): bool
    {
        return $this->findIneligibilityMessage($employee, $date) === null;
    }

    // the credit one due date gives the employee, before the cap; null when the employee is not employed or not eligible then
    public function findDueCredit(Employee $employee, CarbonImmutable $dueDate): ?BigDecimal
    {
        if (! $employee->isEmployedOn($dueDate) || ! $this->isEligible($employee, $dueDate)) {
            return null;
        }

        return BigDecimal::of($this->accrual_days);
    }

    /** @return list<CarbonImmutable> the due dates still to process on the run date, oldest first */
    public function listDueDates(CarbonImmutable $runDate): array
    {
        if ($this->accrual_method === self::ACCRUAL_NONE) {
            return [];
        }

        $isMonthly = $this->accrual_method === self::ACCRUAL_MONTHLY;
        $earliest = $this->accrual_starts_on->toImmutable();

        if ($this->accrued_through !== null) {
            $earliest = $earliest->max($this->accrued_through->toImmutable()->addDay());
        }

        $dueDate = $isMonthly ? $earliest->startOfMonth() : $earliest->startOfYear();
        $dueDates = [];

        while ($dueDate->lessThanOrEqualTo($runDate)) {
            if ($dueDate->greaterThanOrEqualTo($earliest)) {
                $dueDates[] = $dueDate;
            }

            $dueDate = $isMonthly ? $dueDate->addMonthNoOverflow() : $dueDate->addYear();
        }

        return $dueDates;
    }

    public function buildAccrualKey(CarbonInterface $dueDate): string
    {
        return $this->accrual_method === self::ACCRUAL_MONTHLY ? 'accrual:'.$dueDate->format('Y-m') : 'accrual:'.$dueDate->format('Y');
    }

    // carried days expire on this date: 1 Jan of the balance year plus the months
    public function findCarriedExpiryDate(int $year): ?CarbonImmutable
    {
        if ($this->carry_over_expiry_months === null) {
            return null;
        }

        return CarbonImmutable::create($year, 1, 1)->addMonthsNoOverflow($this->carry_over_expiry_months);
    }

    private function hasEnoughService(Employee $employee, CarbonInterface $date): bool
    {
        if ($this->min_service_months <= 0) {
            return true;
        }

        return $employee->hire_date !== null
            && $employee->hire_date->toImmutable()->addMonthsNoOverflow($this->min_service_months)->toDateString() <= $date->toDateString();
    }
}
