<?php

namespace App\Models;

use Database\Factories\PayPeriodFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayPeriod extends Model
{
    /** @use HasFactory<PayPeriodFactory> */
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PAYROLL = 'in_payroll';

    public const STATUS_PAID = 'paid';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_IN_PAYROLL, self::STATUS_PAID];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['start_date', 'end_date', 'pay_date', 'cutoff_index'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_OPEN,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'pay_date' => 'date:Y-m-d',
            'cutoff_index' => 'integer',
        ];
    }

    /** @return BelongsTo<PaySchedule, $this> */
    public function paySchedule(): BelongsTo
    {
        return $this->belongsTo(PaySchedule::class);
    }

    /** @return HasMany<PayrollRun, $this> */
    public function payrollRuns(): HasMany
    {
        return $this->hasMany(PayrollRun::class);
    }

    /**
     * Employees whose pay schedule on the period's start date is this period's schedule, and who were not separated before it.
     * With none in force yet, the employee's first assignment counts when it starts inside the period.
     *
     * @return list<int>
     */
    public function findMemberEmployeeIds(): array
    {
        $startDate = $this->start_date->toDateString();
        $assignments = EmployeePaySchedule::whereDate('effective_from', '<=', $this->end_date->toDateString())
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get(['employee_id', 'pay_schedule_id', 'effective_from']);

        // ordered oldest first, so the last assignment seen per employee on or before the start date is the one in force
        $scheduleIdByEmployee = [];

        foreach ($assignments as $assignment) {
            $isInForce = $assignment->effective_from->toDateString() <= $startDate;
            $hasNone = ! isset($scheduleIdByEmployee[$assignment->employee_id]);
            $scheduleIdByEmployee[$assignment->employee_id] = $isInForce || $hasNone ? (int) $assignment->pay_schedule_id : $scheduleIdByEmployee[$assignment->employee_id];
        }

        $memberIds = array_keys(array_filter($scheduleIdByEmployee, fn (int $scheduleId) => $scheduleId === (int) $this->pay_schedule_id));

        return Employee::whereIn('id', $memberIds)
            ->where(fn ($query) => $query->whereNull('separation_date')->orWhereDate('separation_date', '>=', $startDate))
            ->pluck('id')
            ->map(fn ($employeeId) => (int) $employeeId)
            ->all();
    }

    // a period that payroll has touched: no longer open, or any run (even a cancelled one) points at it
    /** @param Builder<PayPeriod> $query */
    public function scopeInPayroll(Builder $query): void
    {
        $query->where(fn (Builder $inPayroll) => $inPayroll->where('status', '!=', self::STATUS_OPEN)->orWhereHas('payrollRuns'));
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }
}
