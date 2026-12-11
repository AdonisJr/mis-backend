<?php

namespace App\Models;

use Database\Factories\PagIbigContributionRateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PagIbigContributionRate extends Model
{
    /** @use HasFactory<PagIbigContributionRateFactory> */
    use HasFactory;

    protected $table = 'pagibig_contribution_rates';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'low_salary_ceiling',
        'ee_low_rate_percent',
        'ee_rate_percent',
        'er_rate_percent',
        'max_fund_salary',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'low_salary_ceiling' => 'decimal:2',
            'ee_low_rate_percent' => 'decimal:2',
            'ee_rate_percent' => 'decimal:2',
            'er_rate_percent' => 'decimal:2',
            'max_fund_salary' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<StatutoryTableVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(StatutoryTableVersion::class, 'statutory_table_version_id');
    }
}
