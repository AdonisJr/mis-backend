<?php

namespace App\Models;

use Database\Factories\PayrollRunItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollRunItem extends Model
{
    /** @use HasFactory<PayrollRunItemFactory> */
    use HasFactory;

    public const KIND_EARNING = 'earning';

    public const KIND_ATTENDANCE = 'attendance';

    public const KIND_DEDUCTION = 'deduction';

    public const KIND_EMPLOYEE_SHARE = 'employee_share';

    public const KIND_EMPLOYER_SHARE = 'employer_share';

    public const KIND_EMPLOYER_COST = 'employer_cost';

    public const KIND_TAX = 'tax';

    // register columns follow this order
    public const KINDS = [self::KIND_EARNING, self::KIND_ATTENDANCE, self::KIND_DEDUCTION, self::KIND_EMPLOYEE_SHARE, self::KIND_EMPLOYER_SHARE, self::KIND_EMPLOYER_COST, self::KIND_TAX];

    public const SOURCE_COMPUTED = 'computed';

    public const SOURCE_CARRY_OVER = 'carry_over';

    public const SOURCE_RECURRING = 'recurring';

    public const SOURCE_LOAN = 'loan';

    public const SOURCE_ADJUSTMENT = 'adjustment';

    public const SOURCE_DEFERRED = 'deferred';

    public const SOURCE_STATUTORY = 'statutory';

    public const SOURCE_BENEFIT = 'benefit';

    public const UNIT_DAY = 'day';

    public const UNIT_HOUR = 'hour';

    public const UNIT_MINUTE = 'minute';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'kind', 'source', 'code', 'name', 'pay_item_type_id', 'account_id', 'taxable',
        'is_thirteenth_month_basic', 'is_sss_base', 'is_philhealth_base', 'is_pagibig_base',
        'quantity', 'unit', 'rate', 'amount', 'deferred_amount',
        'employee_recurring_item_id', 'employee_loan_id', 'statutory_table_version_id', 'benefit_enrollment_id', 'remarks',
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
        'amount' => '0.00',
        'deferred_amount' => '0.00',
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
            'quantity' => 'decimal:2',
            'rate' => 'decimal:4',
            'amount' => 'decimal:2',
            'deferred_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<PayrollRunLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollRunLine::class, 'payroll_run_line_id');
    }

    /** @return BelongsTo<PayItemType, $this> */
    public function payItemType(): BelongsTo
    {
        return $this->belongsTo(PayItemType::class);
    }

    /** @return BelongsTo<EmployeeLoan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(EmployeeLoan::class, 'employee_loan_id');
    }

    /** @return BelongsTo<BenefitEnrollment, $this> */
    public function benefitEnrollment(): BelongsTo
    {
        return $this->belongsTo(BenefitEnrollment::class);
    }
}
