<?php

namespace App\Models;

use App\Support\AssessmentCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Factories\EmployeeLoanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class EmployeeLoan extends Model
{
    /** @use HasFactory<EmployeeLoanFactory> */
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_PAID, self::STATUS_CANCELLED];

    public const PAYMENTS_FLAG_ATTRIBUTE = 'payments_exists';

    public const NOT_ACTIVE_MESSAGE = 'The loan is not active.';

    public const PAYMENT_RANGE_MESSAGE = 'A loan payment must be above zero and not above the balance.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['pay_item_type_id', 'principal', 'amortization', 'start_date'];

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
            'principal' => 'decimal:2',
            'amortization' => 'decimal:2',
            'balance' => 'decimal:2',
            'start_date' => 'date:Y-m-d',
            'cancelled_at' => 'datetime',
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

    /** @return HasMany<EmployeeLoanPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(EmployeeLoanPayment::class)->orderBy('id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isEditable(): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        // the list preloads the flag with withExists, so a list needs no query per row
        if (array_key_exists(self::PAYMENTS_FLAG_ATTRIBUTE, $this->attributes)) {
            return ! $this->attributes[self::PAYMENTS_FLAG_ATTRIBUTE];
        }

        return ! $this->payments()->exists();
    }

    public function countPayments(): int
    {
        return $this->countPaymentsFor(BigDecimal::of($this->principal));
    }

    public function countRemainingPayments(): int
    {
        return $this->isActive() ? $this->countPaymentsFor(BigDecimal::of($this->balance)) : 0;
    }

    public function calculateAmortizationDue(): BigDecimal
    {
        return BigDecimal::min(BigDecimal::of($this->amortization), BigDecimal::of($this->balance));
    }

    /** @return list<array{sequence: int, amount: string, balance_after: string}> */
    public function buildSchedule(): array
    {
        if (! $this->isActive()) {
            return [];
        }

        $remaining = BigDecimal::of($this->balance);
        $amortization = BigDecimal::of($this->amortization);
        $scheduleRows = [];

        for ($sequence = 1; $remaining->isPositive(); $sequence++) {
            $installment = BigDecimal::min($amortization, $remaining);
            $remaining = $remaining->minus($installment);
            $scheduleRows[] = [
                'sequence' => $sequence,
                'amount' => AssessmentCalculator::formatMoney($installment),
                'balance_after' => AssessmentCalculator::formatMoney($remaining),
            ];
        }

        return $scheduleRows;
    }

    /** The caller holds the loan row lock; the balance changes only here. */
    public function recordPayment(EmployeeLoanPayment $payment): void
    {
        $paymentAmount = BigDecimal::of($payment->amount);
        $balance = BigDecimal::of($this->balance);

        if (! $this->isActive()) {
            throw new InvalidArgumentException(self::NOT_ACTIVE_MESSAGE);
        }

        if (! $paymentAmount->isPositive() || $paymentAmount->isGreaterThan($balance)) {
            throw new InvalidArgumentException(self::PAYMENT_RANGE_MESSAGE);
        }

        $payment->employee_loan_id = $this->id;
        $payment->save();
        $newBalance = $balance->minus($paymentAmount);
        $this->forceFill([
            'balance' => AssessmentCalculator::formatMoney($newBalance),
            'status' => $newBalance->isZero() ? self::STATUS_PAID : self::STATUS_ACTIVE,
        ])->save();
    }

    private function countPaymentsFor(BigDecimal $amount): int
    {
        return $amount->dividedBy($this->amortization, 0, RoundingMode::Up)->toInt();
    }
}
