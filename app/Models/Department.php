<?php

namespace App\Models;

use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    public const EMPLOYEE_FLAG_ATTRIBUTE = 'employees_exists';

    public const POSITION_FLAG_ATTRIBUTE = 'positions_exists';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'code', 'head_employee_id'];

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

    /** @return BelongsTo<Employee, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'head_employee_id');
    }

    /** @return HasMany<Employee, $this> */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /** @return HasMany<Position, $this> */
    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }

    /** @param Builder<Department> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    /** @param Builder<Department> $query */
    public function scopeWithSameCode(Builder $query, string $code): void
    {
        $query->whereRaw('LOWER(code) = LOWER(?)', [$code]);
    }

    public function isUsed(): bool
    {
        // the list preloads both flags with withExists, so a list needs no query per row
        if (array_key_exists(self::EMPLOYEE_FLAG_ATTRIBUTE, $this->attributes) && array_key_exists(self::POSITION_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::EMPLOYEE_FLAG_ATTRIBUTE] || (bool) $this->attributes[self::POSITION_FLAG_ATTRIBUTE];
        }

        return $this->employees()->exists() || $this->positions()->exists();
    }
}
