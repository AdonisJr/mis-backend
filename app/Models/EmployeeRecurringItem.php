<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\EmployeeRecurringItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployeeRecurringItem extends Model
{
    /** @use HasFactory<EmployeeRecurringItemFactory> */
    use HasFactory;

    public const AMOUNT_BASIS_PER_PERIOD = 'per_period';

    public const AMOUNT_BASIS_PER_MONTH = 'per_month';

    public const AMOUNT_BASES = [self::AMOUNT_BASIS_PER_PERIOD, self::AMOUNT_BASIS_PER_MONTH];

    public const CUTOFF_EVERY = 'every';

    public const CUTOFF_FIRST = 'first';

    public const CUTOFF_SECOND = 'second';

    public const CUTOFFS = [self::CUTOFF_EVERY, self::CUTOFF_FIRST, self::CUTOFF_SECOND];

    public const CUTOFF_INDEXES = [self::CUTOFF_FIRST => 1, self::CUTOFF_SECOND => 2];

    public const LOCKED_MESSAGE = 'The recurring item was used in an approved payroll run. Only its end date can change.';

    public const END_DATE_LOCKED_MESSAGE = 'The end date cannot be before the last approved pay period\'s end.';

    private const LOCKED_ATTRIBUTES = ['pay_item_type_id', 'amount', 'amount_basis', 'start_date', 'cutoff'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['pay_item_type_id', 'amount', 'amount_basis', 'start_date', 'end_date', 'cutoff'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<PayItemType, $this> */
    public function payItemType(): BelongsTo
    {
        return $this->belongsTo(PayItemType::class);
    }

    /** @return HasMany<PayrollRunItem, $this> */
    public function payrollRunItems(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class);
    }

    // the end date of the last pay period of an approved run that used the item, or null when no locking run did
    public function findLockedThrough(): ?string
    {
        $lastPeriodEnd = $this->payrollRunItems()
            ->join('payroll_run_lines', 'payroll_run_lines.id', '=', 'payroll_run_items.payroll_run_line_id')
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_run_lines.payroll_run_id')
            ->join('pay_periods', 'pay_periods.id', '=', 'payroll_runs.pay_period_id')
            ->whereIn('payroll_runs.status', PayrollRun::LOCKING_STATUSES)
            ->max('pay_periods.end_date');

        return $lastPeriodEnd === null ? null : substr((string) $lastPeriodEnd, 0, 10);
    }

    /**
     * @param  array<string, mixed>  $attributes  the item columns about to be saved
     * @return array{message: string, errors?: array<string, list<string>>}|null a refusal: a message alone, or an end date error
     */
    public function findLockError(array $attributes): ?array
    {
        $lockedThrough = $this->findLockedThrough();

        if ($lockedThrough === null) {
            return null;
        }

        if ($this->hasLockedChange($attributes)) {
            return ['message' => self::LOCKED_MESSAGE];
        }

        $newEndDate = $attributes['end_date'] ?? null;

        if ($newEndDate !== null && $newEndDate < $lockedThrough) {
            return ['message' => self::END_DATE_LOCKED_MESSAGE, 'errors' => ['end_date' => [self::END_DATE_LOCKED_MESSAGE]]];
        }

        return null;
    }

    /** @param array<string, mixed> $attributes */
    private function hasLockedChange(array $attributes): bool
    {
        foreach (self::LOCKED_ATTRIBUTES as $lockedAttribute) {
            $isChanged = ! $this->isSameValue($lockedAttribute, $attributes[$lockedAttribute] ?? null);

            if ($isChanged) {
                return true;
            }
        }

        return false;
    }

    private function isSameValue(string $attribute, mixed $newValue): bool
    {
        $currentValue = $this->{$attribute};

        return match ($attribute) {
            'amount' => BigDecimal::of($currentValue)->isEqualTo(BigDecimal::of($newValue ?? '0')),
            'start_date' => $currentValue->toDateString() === (string) $newValue,
            default => (string) $currentValue === (string) $newValue,
        };
    }
}
