<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AccountingPeriodFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class AccountingPeriod extends Model
{
    /** @use HasFactory<AccountingPeriodFactory> */
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_CLOSED];

    public const MIN_YEAR = 2000;

    public const MAX_YEAR = 2099;

    public const MONTHS_PER_YEAR = 12;

    public const LABEL_FORMAT = 'F Y';

    public const MONTH_KEY_FORMAT = 'Y-m';

    public const TRANSACTION_ATTEMPTS = 3;

    public const DETAIL_RELATIONS = ['closer', 'reopener'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['year', 'month'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => self::STATUS_OPEN];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'closed_by' => 'integer',
            'reopened_by' => 'integer',
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    /** @param Builder<AccountingPeriod> $query */
    public function scopeClosed(Builder $query): void
    {
        $query->where('status', self::STATUS_CLOSED);
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function getStartDate(): CarbonImmutable
    {
        return CarbonImmutable::create($this->year, $this->month, 1)->startOfDay();
    }

    public function getEndDate(): CarbonImmutable
    {
        return $this->getStartDate()->endOfMonth()->startOfDay();
    }

    public function getLabel(): string
    {
        return $this->getStartDate()->format(self::LABEL_FORMAT);
    }

    public static function isClosedOn(string $date): bool
    {
        $day = CarbonImmutable::parse($date);

        return self::closed()->where('year', $day->year)->where('month', $day->month)->exists();
    }

    /** @return Collection<int, string> 'Y-m' keys of the closed months */
    public static function listClosedMonthKeys(): Collection
    {
        return self::closed()->get(['year', 'month'])
            ->map(fn (self $period) => $period->getStartDate()->format(self::MONTH_KEY_FORMAT))
            ->values();
    }

    /** Lazy rows: the month's row is created on first need, then re-read under a row lock. */
    public static function lockForMonth(int $year, int $month): self
    {
        $now = now();
        self::query()->insertOrIgnore(['year' => $year, 'month' => $month, 'status' => self::STATUS_OPEN, 'created_at' => $now, 'updated_at' => $now]);

        return self::where('year', $year)->where('month', $month)->lockForUpdate()->firstOrFail();
    }

    /** @return Collection<int, AccountingPeriod> */
    public static function lockYear(int $year): Collection
    {
        return self::where('year', $year)->orderBy('month')->lockForUpdate()->get();
    }

    public static function findLatestClosed(): ?self
    {
        return self::closed()->orderByDesc('year')->orderByDesc('month')->first();
    }
}
