<?php

namespace App\Models;

use Database\Factories\PhilHealthPremiumRateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhilHealthPremiumRate extends Model
{
    /** @use HasFactory<PhilHealthPremiumRateFactory> */
    use HasFactory;

    protected $table = 'philhealth_premium_rates';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'rate_percent',
        'income_floor',
        'income_ceiling',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate_percent' => 'decimal:2',
            'income_floor' => 'decimal:2',
            'income_ceiling' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<StatutoryTableVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(StatutoryTableVersion::class, 'statutory_table_version_id');
    }
}
