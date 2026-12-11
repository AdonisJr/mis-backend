<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function isSeparated(): bool
    {
        return $this->employment_status === self::STATUS_SEPARATED;
    }

    public function hasHistory(): bool
    {
        return $this->rateChanges()->exists()
            || $this->documents()->exists()
            || $this->contracts()->exists()
            || $this->recurringItems()->exists()
            || $this->loans()->exists();
    }
}
