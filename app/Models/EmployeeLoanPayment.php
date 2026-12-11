<?php

namespace App\Models;

use Database\Factories\EmployeeLoanPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeLoanPayment extends Model
{
    /** @use HasFactory<EmployeeLoanPaymentFactory> */
    use HasFactory;

    public const SOURCE_PAYROLL = 'payroll';

    public const SOURCE_MANUAL_ADJUSTMENT = 'manual_adjustment';

    public const SOURCES = [self::SOURCE_PAYROLL, self::SOURCE_MANUAL_ADJUSTMENT];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['amount', 'source', 'reason', 'pay_period_id', 'payroll_reference', 'paid_on', 'recorded_by_user_id'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_on' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<EmployeeLoan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(EmployeeLoan::class, 'employee_loan_id');
    }

    /** @return BelongsTo<PayPeriod, $this> */
    public function payPeriod(): BelongsTo
    {
        return $this->belongsTo(PayPeriod::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
