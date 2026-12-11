<?php

namespace App\Models;

use Database\Factories\PositionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Position extends Model
{
    /** @use HasFactory<PositionFactory> */
    use HasFactory;

    public const EMPLOYEE_FLAG_ATTRIBUTE = 'employees_exists';

    public const CONTRACT_FLAG_ATTRIBUTE = 'contracts_exists';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['title', 'department_id'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return HasMany<Employee, $this> */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /** @return HasMany<EmploymentContract, $this> */
    public function contracts(): HasMany
    {
        return $this->hasMany(EmploymentContract::class);
    }

    /** @param Builder<Position> $query */
    public function scopeWithSameTitle(Builder $query, string $title): void
    {
        $query->whereRaw('LOWER(title) = LOWER(?)', [$title]);
    }

    public function isUsed(): bool
    {
        // the list preloads both flags with withExists, so a list needs no query per row
        if (array_key_exists(self::EMPLOYEE_FLAG_ATTRIBUTE, $this->attributes) && array_key_exists(self::CONTRACT_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::EMPLOYEE_FLAG_ATTRIBUTE] || (bool) $this->attributes[self::CONTRACT_FLAG_ATTRIBUTE];
        }

        return $this->employees()->exists() || $this->contracts()->exists();
    }
}
