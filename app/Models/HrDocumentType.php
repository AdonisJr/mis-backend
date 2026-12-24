<?php

namespace App\Models;

use Database\Factories\HrDocumentTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HrDocumentType extends Model
{
    /** @use HasFactory<HrDocumentTypeFactory> */
    use HasFactory;

    public const USED_FLAG_ATTRIBUTE = 'documents_exists';

    public const RESUME_NAME = 'Resume';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'description', 'is_employee_visible'];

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
            'is_employee_visible' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<EmployeeDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /** @param Builder<HrDocumentType> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    public function isUsed(): bool
    {
        // the list preloads the flag with withExists, so a list needs no query per row
        if (array_key_exists(self::USED_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::USED_FLAG_ATTRIBUTE];
        }

        return $this->documents()->exists();
    }
}
