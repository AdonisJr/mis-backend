<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\TaxExemptionCeilingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxExemptionCeiling extends Model
{
    /** @use HasFactory<TaxExemptionCeilingFactory> */
    use HasFactory;

    public const KEY_THIRTEENTH_MONTH_AND_OTHER_BENEFITS = 'thirteenth_month_and_other_benefits';

    public const KEYS = [self::KEY_THIRTEENTH_MONTH_AND_OTHER_BENEFITS];

    public const TRANSACTION_ATTEMPTS = 3;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['key', 'amount', 'effective_from'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'effective_from' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // inclusive on the start date; whereDate because data migrations store Y-m-d and Eloquent stores Y-m-d 00:00:00
    public static function findInForce(string $key, CarbonInterface $date): ?self
    {
        return self::query()
            ->where('key', $key)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->orderByDesc('effective_from')
            ->first();
    }

    public function isInForce(): bool
    {
        return self::findInForce($this->key, today())?->is($this) === true;
    }
}
