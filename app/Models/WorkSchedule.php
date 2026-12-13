<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\WorkScheduleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkSchedule extends Model
{
    /** @use HasFactory<WorkScheduleFactory> */
    use HasFactory;

    public const EMPLOYEE_FLAG_ATTRIBUTE = 'employee_assignments_exists';

    public const TRANSACTION_ATTEMPTS = 3;

    private const WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'break_minutes', 'grace_minutes'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'is_default' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'break_minutes' => 'integer',
            'grace_minutes' => 'integer',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    /** @return HasMany<WorkScheduleDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(WorkScheduleDay::class)->orderBy('weekday');
    }

    /** @return HasMany<EmployeeWorkSchedule, $this> */
    public function employeeAssignments(): HasMany
    {
        return $this->hasMany(EmployeeWorkSchedule::class);
    }

    /** @param Builder<WorkSchedule> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    public static function findDefault(): ?self
    {
        return self::query()->where('is_default', true)->first();
    }

    public function findDayFor(CarbonInterface $date): ?WorkScheduleDay
    {
        return $this->days->firstWhere('weekday', $date->dayOfWeekIso);
    }

    /** @return list<int> */
    public function listRestDays(): array
    {
        $workWeekdays = $this->days->pluck('weekday')->map(fn ($weekday) => (int) $weekday)->all();

        return array_values(array_diff(self::WEEKDAYS, $workWeekdays));
    }

    public function isUsed(): bool
    {
        // the list preloads the flag with withExists, so a list needs no query per row
        if (array_key_exists(self::EMPLOYEE_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::EMPLOYEE_FLAG_ATTRIBUTE];
        }

        return $this->employeeAssignments()->exists();
    }
}
