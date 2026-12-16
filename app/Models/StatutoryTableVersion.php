<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\StatutoryTableVersionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StatutoryTableVersion extends Model
{
    /** @use HasFactory<StatutoryTableVersionFactory> */
    use HasFactory;

    public const AGENCY_SSS = 'sss';

    public const AGENCY_PHILHEALTH = 'philhealth';

    public const AGENCY_PAGIBIG = 'pagibig';

    public const AGENCY_BIR_WITHHOLDING = 'bir_withholding';

    public const AGENCIES = [self::AGENCY_SSS, self::AGENCY_PHILHEALTH, self::AGENCY_PAGIBIG, self::AGENCY_BIR_WITHHOLDING];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_ACTIVE];

    public const TRANSACTION_ATTEMPTS = 3;

    public const OPEN_END_DATE = '9999-12-31';

    public const ROW_RELATIONS = [
        self::AGENCY_SSS => 'sssBrackets',
        self::AGENCY_PHILHEALTH => 'philHealthRates',
        self::AGENCY_PAGIBIG => 'pagIbigRates',
        self::AGENCY_BIR_WITHHOLDING => 'withholdingBrackets',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'effective_from',
        'effective_to',
        'source_circular',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'activated_at' => 'datetime',
        ];
    }

    /** @return HasMany<SssContributionBracket, $this> */
    public function sssBrackets(): HasMany
    {
        return $this->hasMany(SssContributionBracket::class)->orderBy('id');
    }

    /** @return HasMany<PhilHealthPremiumRate, $this> */
    public function philHealthRates(): HasMany
    {
        return $this->hasMany(PhilHealthPremiumRate::class)->orderBy('id');
    }

    /** @return HasMany<PagIbigContributionRate, $this> */
    public function pagIbigRates(): HasMany
    {
        return $this->hasMany(PagIbigContributionRate::class)->orderBy('id');
    }

    /** @return HasMany<WithholdingTaxBracket, $this> */
    public function withholdingBrackets(): HasMany
    {
        return $this->hasMany(WithholdingTaxBracket::class)->orderBy('id');
    }

    /** @param Builder<StatutoryTableVersion> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);
    }

    public static function findInForce(string $agency, CarbonInterface $onDate): ?self
    {
        $payDate = $onDate->toDateString();

        // whereDate: seed migrations store Y-m-d and Eloquent stores Y-m-d 00:00:00, so a raw comparison breaks the inclusive edges
        return self::active()
            ->where('agency', $agency)
            ->whereDate('effective_from', '<=', $payDate)
            ->where(fn (Builder $rangeQuery) => $rangeQuery->whereNull('effective_to')->orWhereDate('effective_to', '>=', $payDate))
            ->orderByDesc('effective_from')
            ->first();
    }

    public function findOverlappingVersion(): ?self
    {
        $rangeStart = $this->effective_from->toDateString();
        $rangeEnd = $this->effective_to?->toDateString() ?? self::OPEN_END_DATE;

        return self::where('agency', $this->agency)
            ->when($this->exists, fn (Builder $query) => $query->whereKeyNot($this->id))
            ->whereDate('effective_from', '<=', $rangeEnd)
            ->where(fn (Builder $rangeQuery) => $rangeQuery
                ->whereDate('effective_to', '>=', $rangeStart)
                ->orWhere(fn (Builder $openQuery) => $openQuery->whereNull('effective_to')->where(fn (Builder $openRuleQuery) => $openRuleQuery
                    ->where('status', self::STATUS_DRAFT)
                    ->orWhereDate('effective_from', '>=', $rangeStart))))
            ->first();
    }

    public function findLatestActive(): ?self
    {
        return self::active()
            ->where('agency', $this->agency)
            ->when($this->exists, fn (Builder $query) => $query->whereKeyNot($this->id))
            ->orderByDesc('effective_from')
            ->first();
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    // a version is locked once a line of a locking run (approved; MIS-55 adds posted and paid) froze it
    public function isLockedByPayroll(): bool
    {
        return PayrollRunLine::whereHas('run', fn (Builder $runQuery) => $runQuery->locking())
            ->where(fn (Builder $versionQuery) => $versionQuery
                ->where('sss_version_id', $this->id)
                ->orWhere('philhealth_version_id', $this->id)
                ->orWhere('pagibig_version_id', $this->id)
                ->orWhere('withholding_version_id', $this->id))
            ->exists();
    }

    public function isEditable(): bool
    {
        return ! $this->isActive() && ! $this->isLockedByPayroll();
    }

    /** @return Collection<int, Model> */
    public function listRows(): Collection
    {
        return $this->{self::ROW_RELATIONS[$this->agency]};
    }

    /** @return HasMany<Model, $this> */
    public function rowsRelation(): HasMany
    {
        return $this->{self::ROW_RELATIONS[$this->agency]}();
    }
}
