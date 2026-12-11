<?php

namespace App\Models;

use Database\Factories\SssContributionBracketFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SssContributionBracket extends Model
{
    /** @use HasFactory<SssContributionBracketFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'range_from',
        'range_to',
        'msc',
        'ee_share',
        'er_share',
        'ec',
        'mpf_ee',
        'mpf_er',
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
            'msc' => 'decimal:2',
            'ee_share' => 'decimal:2',
            'er_share' => 'decimal:2',
            'ec' => 'decimal:2',
            'mpf_ee' => 'decimal:2',
            'mpf_er' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<StatutoryTableVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(StatutoryTableVersion::class, 'statutory_table_version_id');
    }
}
