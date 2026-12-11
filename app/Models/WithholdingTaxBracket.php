<?php

namespace App\Models;

use Database\Factories\WithholdingTaxBracketFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WithholdingTaxBracket extends Model
{
    /** @use HasFactory<WithholdingTaxBracketFactory> */
    use HasFactory;

    public const FREQUENCIES = ['daily', 'weekly', 'semi_monthly', 'monthly', 'annual'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'frequency',
        'range_from',
        'range_to',
        'base_tax',
        'rate_percent',
        'excess_over',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'range_from' => 'decimal:2',
            'range_to' => 'decimal:2',
            'base_tax' => 'decimal:2',
            'rate_percent' => 'decimal:2',
            'excess_over' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<StatutoryTableVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(StatutoryTableVersion::class, 'statutory_table_version_id');
    }
}
