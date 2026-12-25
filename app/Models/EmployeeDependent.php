<?php

namespace App\Models;

use Database\Factories\EmployeeDependentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class EmployeeDependent extends Model
{
    /** @use HasFactory<EmployeeDependentFactory> */
    use HasFactory;

    public const RELATIONSHIPS = ['spouse', 'child', 'parent', 'sibling'];

    public const AUDIT_FIELD = 'dependents';

    public const AUDIT_PREFIX = 'dependents.';

    public const COVERED_DELETE_MESSAGE = 'The dependent is covered by an active benefit enrollment and cannot be deleted.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['last_name', 'first_name', 'middle_name', 'relationship', 'birth_date', 'sex', 'is_pwd'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_pwd' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date:Y-m-d',
            'is_pwd' => 'boolean',
        ];
    }

    /** @return array{id: int, last_name: string, first_name: string, middle_name: string|null, relationship: string} */
    public function describeCovered(): array
    {
        return ['id' => $this->id, 'last_name' => $this->last_name, 'first_name' => $this->first_name, 'middle_name' => $this->middle_name, 'relationship' => $this->relationship];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsToMany<BenefitEnrollment, $this> */
    public function enrollments(): BelongsToMany
    {
        return $this->belongsToMany(BenefitEnrollment::class, 'benefit_enrollment_dependents')->withTimestamps();
    }

    // in force by date, not by status: an enrollment ended with a future end date still bills
    /** @return BelongsToMany<BenefitEnrollment, $this> */
    public function activeEnrollments(): BelongsToMany
    {
        return $this->enrollments()->notEndedBefore(today()->toDateString());
    }
}
