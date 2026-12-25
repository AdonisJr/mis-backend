<?php

namespace App\Models;

use App\Support\BenefitPremiumCalculator;
use Carbon\CarbonImmutable;
use Database\Factories\BenefitEnrollmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BenefitEnrollment extends Model
{
    /** @use HasFactory<BenefitEnrollmentFactory> */
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_ENDED];

    public const AUDIT_FIELD = 'benefit_enrollments';

    public const ENDED_AUDIT_FIELDS = ['benefit_enrollments.end_date', 'benefit_enrollments.status'];

    public const INACTIVE_PLAN_MESSAGE = 'Choose an active benefit plan.';

    public const OVERLAP_MESSAGE = 'The employee is already enrolled in this plan on this date or later.';

    public const BEFORE_HIRE_MESSAGE = 'The effective date must be on or after the hire date.';

    public const FOREIGN_DEPENDENT_MESSAGE = 'The dependent does not belong to this employee.';

    public const ALREADY_ENDED_MESSAGE = 'The enrollment has already ended.';

    public const END_BEFORE_START_MESSAGE = 'The end date must be on or after the effective date.';

    public const EFFECTIVE_DATE_LOCKED_MESSAGE = 'The effective date must be after the last approved pay period\'s end.';

    public const END_DATE_LOCKED_MESSAGE = 'The end date cannot be before the last approved pay period\'s end.';

    public const USED_DELETE_MESSAGE = 'The enrollment was used in an approved payroll run and cannot be deleted. End it instead.';

    public const RELATIONS = ['employee.department', 'plan.rates', 'dependents'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['benefit_plan_id', 'member_no', 'effective_date'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<BenefitPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(BenefitPlan::class, 'benefit_plan_id');
    }

    /** @return BelongsToMany<EmployeeDependent, $this> */
    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(EmployeeDependent::class, 'benefit_enrollment_dependents')->withTimestamps()->orderBy('last_name')->orderBy('first_name');
    }

    /** @return HasMany<PayrollRunItem, $this> */
    public function payrollRunItems(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class);
    }

    /** @param Builder<BenefitEnrollment> $query */
    public function scopeStartedBy(Builder $query, string $date): void
    {
        $query->whereDate('benefit_enrollments.effective_date', '<=', $date);
    }

    /** @param Builder<BenefitEnrollment> $query */
    public function scopeNotEndedBefore(Builder $query, string $date): void
    {
        $query->where(fn (Builder $endQuery) => $endQuery->whereNull('benefit_enrollments.end_date')->orWhereDate('benefit_enrollments.end_date', '>=', $date));
    }

    // the end date of the last pay period of an approved run that charged this enrollment, or null when no locking run did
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

    // the end date of the last pay period of an approved regular run that paid the employee
    public static function findEmployeeLockedThrough(Employee $employee): ?string
    {
        $lastPeriodEnd = $employee->payrollRunLines()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_run_lines.payroll_run_id')
            ->join('pay_periods', 'pay_periods.id', '=', 'payroll_runs.pay_period_id')
            ->where('payroll_runs.type', PayrollRun::TYPE_REGULAR)
            ->whereIn('payroll_runs.status', PayrollRun::LOCKING_STATUSES)
            ->max('pay_periods.end_date');

        return $lastPeriodEnd === null ? null : substr((string) $lastPeriodEnd, 0, 10);
    }

    // today, kept inside the enrollment's own dates, so a future or ended enrollment still shows its figures
    public function findShareDate(): CarbonImmutable
    {
        $shareDate = CarbonImmutable::today()->max($this->effective_date);

        return $this->end_date === null ? $shareDate : $shareDate->min($this->end_date);
    }

    /** @return array{monthly_premium: string, employee_share: string, employer_share: string}|null null when no rate is in force on the share date */
    public function calculateShares(): ?array
    {
        $rate = $this->plan->findRateOn($this->findShareDate());

        return $rate === null ? null : (new BenefitPremiumCalculator($rate))->calculate($this->dependents->count());
    }
}
