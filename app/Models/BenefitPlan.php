<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\BenefitPlanFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BenefitPlan extends Model
{
    /** @use HasFactory<BenefitPlanFactory> */
    use HasFactory;

    public const TYPE_HMO = 'hmo';

    public const TYPE_GROUP_LIFE = 'group_life';

    public const TYPE_GROUP_ACCIDENT = 'group_accident';

    public const TYPE_RETIREMENT_FUND = 'retirement_fund';

    public const TYPE_OTHER = 'other';

    public const TYPES = [self::TYPE_HMO, self::TYPE_GROUP_LIFE, self::TYPE_GROUP_ACCIDENT, self::TYPE_RETIREMENT_FUND, self::TYPE_OTHER];

    public const TRANSACTION_ATTEMPTS = 3;

    public const LABEL_FORMAT = '%s — %s';

    public const NAME_TAKEN_MESSAGE = 'A benefit plan with this provider and name already exists.';

    public const USED_DELETE_MESSAGE = 'The benefit plan has enrollments and cannot be deleted. Deactivate it instead.';

    public const ACTIVE_ENROLLMENTS_MESSAGE = 'End the active enrollments before deactivating the plan.';

    public const DETAIL_RELATIONS = ['rates'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['type', 'provider', 'name', 'coverage_period', 'eligible_employment_types', 'min_service_months'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'min_service_months' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'eligible_employment_types' => 'array',
            'is_active' => 'boolean',
            'min_service_months' => 'integer',
        ];
    }

    /** @return HasMany<BenefitPlanRate, $this> */
    public function rates(): HasMany
    {
        return $this->hasMany(BenefitPlanRate::class)->orderBy('effective_from')->orderBy('id');
    }

    /** @return HasMany<BenefitEnrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(BenefitEnrollment::class);
    }

    /** @param Builder<BenefitPlan> $query */
    public function scopeWithSameProvider(Builder $query, string $provider): void
    {
        $query->whereRaw('LOWER(provider) = LOWER(?)', [$provider]);
    }

    /** @param Builder<BenefitPlan> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    // an enrollment is counted while it is in force, whatever its status says
    /** @return array<string, \Closure(Builder<BenefitEnrollment>): void> */
    public static function listEnrollmentCounts(): array
    {
        return ['enrollments as active_enrollment_count' => fn (Builder $query) => $query->notEndedBefore(today()->toDateString())];
    }

    // inclusive on the effective date
    public function findRateOn(CarbonInterface $date): ?BenefitPlanRate
    {
        return $this->rates->last(fn (BenefitPlanRate $rate) => $rate->effective_from->toDateString() <= $date->toDateString());
    }

    /** @return array{id: int, type: string, provider: string, name: string} */
    public function describeRef(): array
    {
        return ['id' => $this->id, 'type' => $this->type, 'provider' => $this->provider, 'name' => $this->name];
    }

    public function formatLabel(): string
    {
        return sprintf(self::LABEL_FORMAT, $this->provider, $this->name);
    }
}
