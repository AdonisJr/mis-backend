<?php

namespace App\Models;

use Database\Factories\CashierCloseoutDenominationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashierCloseoutDenomination extends Model
{
    /** @use HasFactory<CashierCloseoutDenominationFactory> */
    use HasFactory;

    public const KIND_BILL = 'bill';

    public const KIND_COIN = 'coin';

    public const DENOMINATIONS = [
        'bill_1000' => ['kind' => self::KIND_BILL, 'value' => '1000.00'],
        'bill_500' => ['kind' => self::KIND_BILL, 'value' => '500.00'],
        'bill_200' => ['kind' => self::KIND_BILL, 'value' => '200.00'],
        'bill_100' => ['kind' => self::KIND_BILL, 'value' => '100.00'],
        'bill_50' => ['kind' => self::KIND_BILL, 'value' => '50.00'],
        'bill_20' => ['kind' => self::KIND_BILL, 'value' => '20.00'],
        'coin_20' => ['kind' => self::KIND_COIN, 'value' => '20.00'],
        'coin_10' => ['kind' => self::KIND_COIN, 'value' => '10.00'],
        'coin_5' => ['kind' => self::KIND_COIN, 'value' => '5.00'],
        'coin_1' => ['kind' => self::KIND_COIN, 'value' => '1.00'],
        'coin_0_25' => ['kind' => self::KIND_COIN, 'value' => '0.25'],
    ];

    public const CODES = ['bill_1000', 'bill_500', 'bill_200', 'bill_100', 'bill_50', 'bill_20', 'coin_20', 'coin_10', 'coin_5', 'coin_1', 'coin_0_25'];

    public const MAX_QUANTITY = 99999;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['denomination', 'quantity'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cashier_closeout_id' => 'integer',
            'quantity' => 'integer',
        ];
    }

    /** @return BelongsTo<CashierCloseout, $this> */
    public function closeout(): BelongsTo
    {
        return $this->belongsTo(CashierCloseout::class, 'cashier_closeout_id');
    }
}
