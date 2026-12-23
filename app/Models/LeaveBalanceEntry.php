<?php

namespace App\Models;

use Database\Factories\LeaveBalanceEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveBalanceEntry extends Model
{
    /** @use HasFactory<LeaveBalanceEntryFactory> */
    use HasFactory;

    public const TYPE_ACCRUAL = 'accrual';

    public const TYPE_CARRY_IN = 'carry_in';

    public const TYPE_CARRY_OUT = 'carry_out';

    public const TYPE_EXPIRY = 'expiry';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const TYPE_REQUEST_DEBIT = 'request_debit';

    public const TYPE_CANCEL_CREDIT = 'cancel_credit';

    public const TYPE_CASH_CONVERSION = 'cash_conversion';

    public const TYPES = [
        self::TYPE_ACCRUAL,
        self::TYPE_CARRY_IN,
        self::TYPE_CARRY_OUT,
        self::TYPE_EXPIRY,
        self::TYPE_ADJUSTMENT,
        self::TYPE_REQUEST_DEBIT,
        self::TYPE_CANCEL_CREDIT,
        self::TYPE_CASH_CONVERSION,
    ];

    // the one balance total each entry type moves
    public const TOTAL_COLUMN_BY_TYPE = [
        self::TYPE_ACCRUAL => 'accrued',
        self::TYPE_CARRY_IN => 'carried_in',
        self::TYPE_ADJUSTMENT => 'adjusted',
        self::TYPE_CARRY_OUT => 'carried_out',
        self::TYPE_EXPIRY => 'expired',
        self::TYPE_REQUEST_DEBIT => 'used',
        self::TYPE_CANCEL_CREDIT => 'used',
        self::TYPE_CASH_CONVERSION => 'used',
    ];

    // these totals count days taken away, so an entry's signed effect is the negative of the change
    public const SUBTRACTING_COLUMNS = ['used', 'carried_out', 'expired'];

    public const KEY_CASH_CONVERSION = 'cash_conversion';

    public const KEY_CARRY_OUT = 'carry_out';

    public const KEY_CARRY_IN = 'carry_in';

    public const KEY_CARRY_FORFEIT = 'carry_forfeit';

    public const KEY_CARRY_EXPIRY = 'carry_expiry';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['entry_type', 'entry_key', 'amount', 'reason', 'leave_request_id', 'user_id'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<LeaveBalance, $this> */
    public function balance(): BelongsTo
    {
        return $this->belongsTo(LeaveBalance::class, 'leave_balance_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
