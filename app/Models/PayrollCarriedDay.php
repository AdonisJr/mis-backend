<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollCarriedDay extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['employee_id', 'date', 'source_line_id', 'pay_basis', 'daily_rate', 'hourly_rate', 'assumed_amount', 'settled_line_id'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'daily_rate' => 'decimal:4',
            'hourly_rate' => 'decimal:4',
            'assumed_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<PayrollRunLine, $this> */
    public function sourceLine(): BelongsTo
    {
        return $this->belongsTo(PayrollRunLine::class, 'source_line_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
