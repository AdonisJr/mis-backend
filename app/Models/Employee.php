<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    public const NUMBER_FORMAT = 'EMP-%04d';

    public const SEXES = ['male', 'female'];

    public const CIVIL_STATUSES = ['single', 'married', 'widowed', 'separated'];

    public const EMPLOYMENT_TYPES = ['regular', 'probationary', 'contractual', 'part_time'];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ON_LEAVE = 'on_leave';

    public const STATUS_SEPARATED = 'separated';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_ON_LEAVE, self::STATUS_SEPARATED];

    public const ACTIVE_STATUSES = [self::STATUS_ACTIVE, self::STATUS_ON_LEAVE];

    public const PAY_BASES = ['monthly', 'daily', 'hourly'];

    public const PAYMENT_METHOD_BANK = 'bank';

    public const PAYMENT_METHODS = [self::PAYMENT_METHOD_BANK, 'cash', 'check'];

    public const SENSITIVE_FIELDS = ['tin', 'sss_no', 'philhealth_no', 'pagibig_mid', 'bank_account_no'];

    public const PAY_PROFILE_FIELDS = ['pay_basis', 'current_rate', 'payment_method', 'bank_name', 'bank_account_no'];

    public const TRANSACTION_ATTEMPTS = 3;

    public const TIMEKEEPING_LOCKED_MESSAGE = 'The date is in a pay period that is already in payroll and cannot change.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'last_name',
        'first_name',
        'middle_name',
        'suffix',
        'sex',
        'birth_date',
        'civil_status',
        'address',
        'contact',
        'personal_email',
        'emergency_contact_name',
        'emergency_contact_relationship',
        'emergency_contact_number',
        'department_id',
        'position_id',
        'employment_type',
        'hire_date',
        'regularization_date',
        'tin',
        'sss_no',
        'philhealth_no',
        'pagibig_mid',
        'bank_account_no',
        'is_substituted_filing',
        'is_minimum_wage_earner',
        'pay_basis',
        'payment_method',
        'bank_name',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'employment_status' => self::STATUS_ACTIVE,
        'is_substituted_filing' => false,
        'is_minimum_wage_earner' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date:Y-m-d',
            'hire_date' => 'date:Y-m-d',
            'regularization_date' => 'date:Y-m-d',
            'separation_date' => 'date:Y-m-d',
            'is_substituted_filing' => 'boolean',
            'is_minimum_wage_earner' => 'boolean',
            'tin' => 'encrypted',
            'sss_no' => 'encrypted',
            'philhealth_no' => 'encrypted',
            'pagibig_mid' => 'encrypted',
            'bank_account_no' => 'encrypted',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // the department relation must be loaded
    /** @return array{id: int, employee_no: string, last_name: string, first_name: string, department: string|null} */
    public function describeBrief(): array
    {
        return ['id' => $this->id, 'employee_no' => $this->employee_no, 'last_name' => $this->last_name, 'first_name' => $this->first_name, 'department' => $this->department?->name];
    }

    /** @return array{id: int, employee_no: string, last_name: string, first_name: string, middle_name: string|null, suffix: string|null, birth_date: string|null} */
    public function describeForFiling(): array
    {
        return [
            'id' => $this->id,
            'employee_no' => $this->employee_no,
            'last_name' => $this->last_name,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'suffix' => $this->suffix,
            'birth_date' => $this->birth_date?->toDateString(),
        ];
    }

    public function findPayslipEmail(): ?string
    {
        return $this->personal_email ?? $this->user?->email;
    }

    public function formatBirthMonthDay(): ?string
    {
        return $this->birth_date?->format('md');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Position, $this> */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    /** @return HasMany<EmployeeRateChange, $this> */
    public function rateChanges(): HasMany
    {
        return $this->hasMany(EmployeeRateChange::class);
    }

    /** @return HasMany<EmployeeDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /** @return HasMany<EmploymentContract, $this> */
    public function contracts(): HasMany
    {
        return $this->hasMany(EmploymentContract::class);
    }

    /** @return HasMany<EmployeeAuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(EmployeeAuditLog::class);
    }

    /** @return HasMany<EmployeePaySchedule, $this> */
    public function payScheduleAssignments(): HasMany
    {
        return $this->hasMany(EmployeePaySchedule::class);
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

    /** @return HasMany<EmployeeTimeLog, $this> */
    public function timeLogs(): HasMany
    {
        return $this->hasMany(EmployeeTimeLog::class);
    }

    /** @return HasMany<EmployeeWorkSchedule, $this> */
    public function workScheduleAssignments(): HasMany
    {
        return $this->hasMany(EmployeeWorkSchedule::class);
    }

    /** @return HasMany<EmployeeDailyRecord, $this> */
    public function dailyRecords(): HasMany
    {
        return $this->hasMany(EmployeeDailyRecord::class);
    }

    /** @return HasMany<TimeCorrection, $this> */
    public function timeCorrections(): HasMany
    {
        return $this->hasMany(TimeCorrection::class);
    }

    /** @return HasMany<OvertimeRequest, $this> */
    public function overtimeRequests(): HasMany
    {
        return $this->hasMany(OvertimeRequest::class);
    }

    /** @return HasMany<EmployeeChangeRequest, $this> */
    public function changeRequests(): HasMany
    {
        return $this->hasMany(EmployeeChangeRequest::class);
    }

    /** @return HasMany<PayrollRunLine, $this> */
    public function payrollRunLines(): HasMany
    {
        return $this->hasMany(PayrollRunLine::class);
    }

    /** @return HasMany<PayrollRunMember, $this> */
    public function payrollRunMembers(): HasMany
    {
        return $this->hasMany(PayrollRunMember::class);
    }

    /** @return HasMany<PayrollRunAdjustment, $this> */
    public function payrollRunAdjustments(): HasMany
    {
        return $this->hasMany(PayrollRunAdjustment::class);
    }

    /** @return HasMany<LeaveBalance, $this> */
    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class);
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /** @return HasOne<EmployeeOnboardingChecklist, $this> */
    public function onboardingChecklist(): HasOne
    {
        return $this->hasOne(EmployeeOnboardingChecklist::class);
    }

    /** @return HasMany<PerformanceReview, $this> */
    public function performanceReviews(): HasMany
    {
        return $this->hasMany(PerformanceReview::class);
    }

    /** @return HasMany<EmployeeDependent, $this> */
    public function dependents(): HasMany
    {
        return $this->hasMany(EmployeeDependent::class)->orderBy('last_name')->orderBy('first_name')->orderBy('id');
    }

    /** @return HasMany<BenefitEnrollment, $this> */
    public function benefitEnrollments(): HasMany
    {
        return $this->hasMany(BenefitEnrollment::class);
    }

    /** @param Builder<Employee> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('employees.employment_status', self::ACTIVE_STATUSES);
    }

    public function findCurrentRateChange(): ?EmployeeRateChange
    {
        return $this->rateChanges()
            ->where('effective_date', '<=', today()->toDateString())
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();
    }

    // inclusive on the effective date; whereDate because data migrations store Y-m-d and Eloquent stores Y-m-d 00:00:00
    public function findRateChangeOn(CarbonInterface $date): ?EmployeeRateChange
    {
        return $this->rateChanges()
            ->whereDate('effective_date', '<=', $date->toDateString())
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();
    }

    public function findLatestRateChange(): ?EmployeeRateChange
    {
        return $this->rateChanges()->orderByDesc('effective_date')->orderByDesc('id')->first();
    }

    // inclusive on the effective date; whereDate because data migrations store Y-m-d and Eloquent stores Y-m-d 00:00:00
    public function findPayScheduleAssignmentOn(CarbonInterface $date): ?EmployeePaySchedule
    {
        return $this->payScheduleAssignments()
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    public function findLatestPayScheduleAssignment(): ?EmployeePaySchedule
    {
        return $this->payScheduleAssignments()->orderByDesc('effective_from')->orderByDesc('id')->first();
    }

    public function assignDefaultPaySchedule(): void
    {
        $defaultSchedule = PaySchedule::findDefault();

        if ($defaultSchedule === null) {
            return;
        }

        $this->payScheduleAssignments()->create(['pay_schedule_id' => $defaultSchedule->id, 'effective_from' => $this->hire_date->toDateString()]);
    }

    // inclusive on the effective date; whereDate for the same reason as the pay schedule lookup
    public function findWorkScheduleAssignmentOn(CarbonInterface $date): ?EmployeeWorkSchedule
    {
        return $this->workScheduleAssignments()
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    public function findLatestWorkScheduleAssignment(): ?EmployeeWorkSchedule
    {
        return $this->workScheduleAssignments()->orderByDesc('effective_from')->orderByDesc('id')->first();
    }

    public function assignDefaultWorkSchedule(): void
    {
        $defaultSchedule = WorkSchedule::findDefault();

        if ($defaultSchedule === null) {
            return;
        }

        $this->workScheduleAssignments()->create(['work_schedule_id' => $defaultSchedule->id, 'effective_from' => $this->hire_date->toDateString()]);
    }

    // a date is locked once a non-open period of the employee's pay schedule on that period's start covers it
    public function isTimekeepingLockedOn(CarbonInterface $date): bool
    {
        $lockedPeriods = PayPeriod::where('status', '!=', PayPeriod::STATUS_OPEN)
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->get();

        return $lockedPeriods->contains(fn (PayPeriod $period) => $this->isMemberOf($period));
    }

    // locked when any non-open period that overlaps the range and counts the employee covers it, rest days included
    public function isTimekeepingLockedBetween(CarbonInterface $dateFrom, CarbonInterface $dateTo): bool
    {
        $lockedPeriods = PayPeriod::where('status', '!=', PayPeriod::STATUS_OPEN)
            ->whereDate('start_date', '<=', $dateTo->toDateString())
            ->whereDate('end_date', '>=', $dateFrom->toDateString())
            ->get();

        return $lockedPeriods->contains(fn (PayPeriod $period) => $this->isMemberOf($period));
    }

    public function isEmployedOn(CarbonInterface $date): bool
    {
        $dateKey = $date->toDateString();

        return ($this->hire_date === null || $this->hire_date->toDateString() <= $dateKey)
            && ($this->separation_date === null || $this->separation_date->toDateString() >= $dateKey);
    }

    private function isMemberOf(PayPeriod $period): bool
    {
        if ($this->separation_date !== null && $this->separation_date->toDateString() < $period->start_date->toDateString()) {
            return false;
        }

        return (int) $this->findMemberAssignmentFor($period)?->pay_schedule_id === (int) $period->pay_schedule_id;
    }

    // the schedule in force on the period's start, else the first assignment when it starts inside the period; PayPeriod::findMemberEmployeeIds() uses the same rule
    private function findMemberAssignmentFor(PayPeriod $period): ?EmployeePaySchedule
    {
        $inForce = $this->findPayScheduleAssignmentOn($period->start_date);

        if ($inForce !== null) {
            return $inForce;
        }

        return $this->payScheduleAssignments()
            ->whereDate('effective_from', '<=', $period->end_date->toDateString())
            ->orderBy('effective_from')
            ->orderBy('id')
            ->first();
    }

    public function isSeparated(): bool
    {
        return $this->employment_status === self::STATUS_SEPARATED;
    }

    // same rule as TimekeepingDecisionAccess::isDepartmentHead
    public function isDepartmentHead(): bool
    {
        return ! $this->isSeparated() && Department::where('head_employee_id', $this->id)->exists();
    }

    public function hasHistory(): bool
    {
        return $this->rateChanges()->exists()
            || $this->documents()->exists()
            || $this->contracts()->exists()
            || $this->recurringItems()->exists()
            || $this->loans()->exists()
            || $this->timeLogs()->exists()
            || $this->timeCorrections()->exists()
            || $this->overtimeRequests()->exists()
            || $this->changeRequests()->exists()
            || $this->leaveRequests()->exists()
            || $this->payrollRunLines()->exists()
            || $this->payrollRunMembers()->exists()
            || $this->payrollRunAdjustments()->exists()
            || $this->benefitEnrollments()->exists()
            || $this->performanceReviews()->where('status', '!=', PerformanceReview::STATUS_NOT_STARTED)->exists()
            || $this->hasNonZeroLeaveEntry();
    }

    // empty balance rows and zero carry-over markers cascade away with the employee, so only a real amount is history
    private function hasNonZeroLeaveEntry(): bool
    {
        return LeaveBalanceEntry::whereHas('balance', fn (Builder $balanceQuery) => $balanceQuery->where('employee_id', $this->id))
            ->where('amount', '!=', 0)
            ->exists();
    }
}
