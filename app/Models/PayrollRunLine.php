<?php

namespace App\Models;

use Database\Factories\PayrollRunLineFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PayrollRunLine extends Model
{
    /** @use HasFactory<PayrollRunLineFactory> */
    use HasFactory;

    public const MONEY_ATTRIBUTES = ['gross_pay', 'taxable_pay', 'employee_shares', 'withholding_tax', 'deductions', 'deferred', 'net_pay', 'employer_shares'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'employee_id', 'employee_no', 'last_name', 'first_name', 'department_id', 'department_name',
        'pay_basis', 'pay_frequency', 'rate', 'factor', 'daily_rate', 'hourly_rate', 'is_minimum_wage_earner',
        'scheduled_days', 'days_worked', 'holidays', 'missing_out_days', 'assumed_days', 'carried_days',
        'late_minutes', 'undertime_minutes', 'overtime_minutes', 'days_absent', 'paid_leave_days',
        'sss_version_id', 'philhealth_version_id', 'pagibig_version_id', 'withholding_version_id', 'contribution_timings',
        'gross_pay', 'taxable_pay', 'employee_shares', 'withholding_tax', 'deductions', 'deferred', 'net_pay', 'employer_shares',
        'warnings', 'blockers', 'is_blocked', 'fingerprint',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_blocked' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate' => 'decimal:2',
            'daily_rate' => 'decimal:4',
            'hourly_rate' => 'decimal:4',
            'is_minimum_wage_earner' => 'boolean',
            'days_absent' => 'decimal:1',
            'paid_leave_days' => 'decimal:1',
            'contribution_timings' => 'array',
            'gross_pay' => 'decimal:2',
            'taxable_pay' => 'decimal:2',
            'employee_shares' => 'decimal:2',
            'withholding_tax' => 'decimal:2',
            'deductions' => 'decimal:2',
            'deferred' => 'decimal:2',
            'net_pay' => 'decimal:2',
            'employer_shares' => 'decimal:2',
            'warnings' => 'array',
            'blockers' => 'array',
            'is_blocked' => 'boolean',
            'paid_on' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<PayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /** @return HasMany<PayrollRunItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class, 'payroll_run_line_id')->orderBy('id');
    }

    /** @return HasOne<PayrollPayslip, $this> */
    public function payslip(): HasOne
    {
        return $this->hasOne(PayrollPayslip::class, 'payroll_run_line_id');
    }

    /** @return BelongsTo<PayrollPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PayrollPayment::class, 'payroll_payment_id');
    }

    /** @param Builder<PayrollRunLine> $query */
    public function scopeUnpaidPayable(Builder $query): void
    {
        $query->where('net_pay', '>', 0)->whereNull('payroll_payment_id');
    }

    // the lines of locked runs paid in the calendar year, the same rule as the payslip year-to-date
    /** @param Builder<PayrollRunLine> $query */
    public function scopeLockedInPayYear(Builder $query, int $year): void
    {
        $query->whereHas('run', fn (Builder $runQuery) => $runQuery
            ->whereIn('payroll_runs.status', PayrollRun::LOCKING_STATUSES)
            ->whereDate('payroll_runs.pay_date', '>=', sprintf('%04d-01-01', $year))
            ->whereDate('payroll_runs.pay_date', '<=', sprintf('%04d-12-31', $year)));
    }

    // the lines of posted runs in a tax year: a final pay run with a data date counts in the year of that date, every other run in the year of its pay date
    /** @param Builder<PayrollRunLine> $query */
    public function scopePostedInTaxYear(Builder $query, int $year): void
    {
        $yearStart = sprintf('%04d-01-01', $year);
        $yearEnd = sprintf('%04d-12-31', $year);
        $isDatedFinalPay = fn (Builder $runQuery) => $runQuery
            ->where('payroll_runs.purpose', PayrollRun::PURPOSE_FINAL_PAY)
            ->whereNotNull('payroll_runs.data_through');

        $query->whereHas('run', fn (Builder $runQuery) => $runQuery
            ->whereIn('payroll_runs.status', PayrollRun::POSTED_STATUSES)
            ->where(fn (Builder $yearQuery) => $yearQuery
                ->where(fn (Builder $finalQuery) => $isDatedFinalPay($finalQuery)
                    ->whereDate('payroll_runs.data_through', '>=', $yearStart)
                    ->whereDate('payroll_runs.data_through', '<=', $yearEnd))
                ->orWhere(fn (Builder $otherQuery) => $otherQuery
                    ->whereNot($isDatedFinalPay)
                    ->whereDate('payroll_runs.pay_date', '>=', $yearStart)
                    ->whereDate('payroll_runs.pay_date', '<=', $yearEnd))));
    }

    public function isPaid(): bool
    {
        return $this->payroll_payment_id !== null;
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
