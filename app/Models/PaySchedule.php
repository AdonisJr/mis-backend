<?php

namespace App\Models;

use Database\Factories\PayScheduleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaySchedule extends Model
{
    /** @use HasFactory<PayScheduleFactory> */
    use HasFactory;

    public const FREQUENCY_SEMI_MONTHLY = 'semi_monthly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCIES = [self::FREQUENCY_SEMI_MONTHLY, self::FREQUENCY_MONTHLY, self::FREQUENCY_WEEKLY];

    public const DEFAULT_FIRST_CUTOFF_END_DAY = 15;

    public const DEFAULT_PAY_WEEKDAY = 5;

    public const RULE_ATTRIBUTES = ['frequency', 'first_cutoff_end_day', 'pay_weekday'];

    public const EMPLOYEE_FLAG_ATTRIBUTE = 'employee_assignments_exists';

    public const LOCKED_PERIOD_FLAG_ATTRIBUTE = 'locked_periods_exists';

    public const PERIODS_FLAG_ATTRIBUTE = 'has_periods';

    public const TRANSACTION_ATTEMPTS = 3;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'frequency', 'first_cutoff_end_day', 'pay_weekday'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'is_default' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'first_cutoff_end_day' => 'integer',
            'pay_weekday' => 'integer',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    /** @return HasMany<PayPeriod, $this> */
    public function periods(): HasMany
    {
        return $this->hasMany(PayPeriod::class);
    }

    /** @return HasMany<EmployeePaySchedule, $this> */
    public function employeeAssignments(): HasMany
    {
        return $this->hasMany(EmployeePaySchedule::class);
    }

    /** @param Builder<PaySchedule> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    public static function findDefault(): ?self
    {
        return self::query()->where('is_default', true)->first();
    }

    public function hasPeriods(): bool
    {
        if (array_key_exists(self::PERIODS_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::PERIODS_FLAG_ATTRIBUTE];
        }

        return $this->periods()->exists();
    }

    /** @param array<string, mixed> $attributes the normalised schedule attributes (an excluded rule is null) */
    public function isRuleChange(array $attributes): bool
    {
        foreach (self::RULE_ATTRIBUTES as $ruleAttribute) {
            if ($this->{$ruleAttribute} !== $attributes[$ruleAttribute]) {
                return true;
            }
        }

        return false;
    }

    public function isUsed(): bool
    {
        // the list preloads both flags with withExists, so a list needs no query per row
        if (array_key_exists(self::EMPLOYEE_FLAG_ATTRIBUTE, $this->attributes) && array_key_exists(self::LOCKED_PERIOD_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::EMPLOYEE_FLAG_ATTRIBUTE] || (bool) $this->attributes[self::LOCKED_PERIOD_FLAG_ATTRIBUTE];
        }

        return $this->employeeAssignments()->exists() || $this->periods()->where('status', '!=', PayPeriod::STATUS_OPEN)->exists();
    }
}
