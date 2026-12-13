<?php

namespace App\Models;

use Carbon\Carbon;
use Database\Factories\EmployeeDailyRecordFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeDailyRecord extends Model
{
    /** @use HasFactory<EmployeeDailyRecordFactory> */
    use HasFactory;

    public const STATUS_PRESENT = 'present';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_ON_LEAVE = 'on_leave';

    public const STATUS_HOLIDAY = 'holiday';

    public const STATUS_REST_DAY = 'rest_day';

    public const STATUSES = [self::STATUS_PRESENT, self::STATUS_ABSENT, self::STATUS_ON_LEAVE, self::STATUS_HOLIDAY, self::STATUS_REST_DAY];

    // every column a derivation writes; the builder upserts exactly these next to employee_id and date
    public const DERIVED_ATTRIBUTES = [
        'status', 'first_in', 'last_out', 'scheduled_start', 'scheduled_end',
        'late_minutes', 'undertime_minutes', 'overtime_minutes',
        'is_missing_out', 'is_early_in', 'is_cross_midnight', 'is_corrected', 'is_half_day_leave',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = self::DERIVED_ATTRIBUTES;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'late_minutes' => 'integer',
            'undertime_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'is_missing_out' => 'boolean',
            'is_early_in' => 'boolean',
            'is_cross_midnight' => 'boolean',
            'is_corrected' => 'boolean',
            'is_half_day_leave' => 'boolean',
        ];
    }

    // no date cast: the upsert key must stay the plain Y-m-d string, while a cast would store Y-m-d 00:00:00 on SQLite
    protected function date(): Attribute
    {
        return Attribute::get(fn (?string $storedDate) => $storedDate === null ? null : Carbon::parse($storedDate)->toDateString());
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
