<?php

namespace App\Models;

use Database\Factories\PayPeriodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }
}
