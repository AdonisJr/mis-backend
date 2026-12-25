<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\BenefitPlanRateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BenefitPlanRate extends Model
{
    /** @use HasFactory<BenefitPlanRateFactory> */
    use HasFactory;

    public const SHARE_TOTAL_MESSAGE = 'The employer and employee shares must total 100%.';

    public const DUPLICATE_DATE_MESSAGE = 'The plan already has a rate effective on this date.';

    public const PERCENT_TOTAL = '100.00';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['effective_from', 'member_premium', 'dependent_premium', 'employer_share_percent', 'employee_share_percent'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'member_premium' => 'decimal:2',
            'dependent_premium' => 'decimal:2',
            'employer_share_percent' => 'decimal:2',
            'employee_share_percent' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<BenefitPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(BenefitPlan::class, 'benefit_plan_id');
    }

    public static function hasValidShareTotal(string $employerPercent, string $employeePercent): bool
    {
        return BigDecimal::of($employerPercent)->plus($employeePercent)->isEqualTo(self::PERCENT_TOTAL);
    }
}
