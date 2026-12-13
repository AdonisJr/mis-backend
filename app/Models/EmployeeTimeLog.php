<?php

namespace App\Models;

use Database\Factories\EmployeeTimeLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeTimeLog extends Model
{
    /** @use HasFactory<EmployeeTimeLogFactory> */
    use HasFactory;

    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    public const DIRECTIONS = [self::DIRECTION_IN, self::DIRECTION_OUT];

    // a tap before this Manila time that follows a dangling `in` of the previous night is that night's `out`
    public const CARRYOVER_CUTOFF = '05:00';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['date', 'scanned_at', 'direction'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'scanned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function resolveOppositeDirection(): string
    {
        return $this->direction === self::DIRECTION_IN ? self::DIRECTION_OUT : self::DIRECTION_IN;
    }
}
