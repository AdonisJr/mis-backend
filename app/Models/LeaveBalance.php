<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\LeaveBalanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveBalance extends Model
{
    /** @use HasFactory<LeaveBalanceFactory> */
    use HasFactory;

    public const TOTAL_COLUMNS = ['carried_in', 'accrued', 'adjusted', 'used', 'carried_out', 'expired'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['employee_id', 'leave_type_id', 'year'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'carried_in' => 'decimal:2',
            'accrued' => 'decimal:2',
            'adjusted' => 'decimal:2',
            'used' => 'decimal:2',
            'carried_out' => 'decimal:2',
            'expired' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return HasMany<LeaveBalanceEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(LeaveBalanceEntry::class)->orderBy('id');
    }

    public function findAvailable(): BigDecimal
    {
        return BigDecimal::of($this->carried_in)
            ->plus($this->accrued)
            ->plus($this->adjusted)
            ->minus($this->used)
            ->minus($this->carried_out)
            ->minus($this->expired)
            ->toScale(2);
    }
}
