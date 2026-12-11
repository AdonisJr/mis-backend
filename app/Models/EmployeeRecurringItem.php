<?php

namespace App\Models;

use Database\Factories\EmployeeRecurringItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeRecurringItem extends Model
{
    /** @use HasFactory<EmployeeRecurringItemFactory> */
    use HasFactory;

    public const AMOUNT_BASIS_PER_PERIOD = 'per_period';

    public const AMOUNT_BASIS_PER_MONTH = 'per_month';

    public const AMOUNT_BASES = [self::AMOUNT_BASIS_PER_PERIOD, self::AMOUNT_BASIS_PER_MONTH];

    public const CUTOFF_EVERY = 'every';

    public const CUTOFF_FIRST = 'first';

    public const CUTOFF_SECOND = 'second';

    public const CUTOFFS = [self::CUTOFF_EVERY, self::CUTOFF_FIRST, self::CUTOFF_SECOND];

    public const CUTOFF_INDEXES = [self::CUTOFF_FIRST => 1, self::CUTOFF_SECOND => 2];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['pay_item_type_id', 'amount', 'amount_basis', 'start_date', 'end_date', 'cutoff'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<PayItemType, $this> */
    public function payItemType(): BelongsTo
    {
        return $this->belongsTo(PayItemType::class);
    }
}
