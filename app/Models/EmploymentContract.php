<?php

namespace App\Models;

use Database\Factories\EmploymentContractFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmploymentContract extends Model
{
    /** @use HasFactory<EmploymentContractFactory> */
    use HasFactory;

    public const TYPES = Employee::EMPLOYMENT_TYPES;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'contract_type',
        'position_id',
        'start_date',
        'end_date',
        'rate_at_signing',
        'remarks',
        'file_path',
        'file_name',
        'file_mime',
        'file_size',
        'uploaded_by_user_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'rate_at_signing' => 'decimal:2',
            'file_size' => 'integer',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<Position, $this> */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }
}
