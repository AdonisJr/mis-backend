<?php

namespace App\Models;

use Database\Factories\OnboardingChecklistTemplateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OnboardingChecklistTemplate extends Model
{
    /** @use HasFactory<OnboardingChecklistTemplateFactory> */
    use HasFactory;

    public const DUPLICATE_NAME_MESSAGE = 'An onboarding template with this name already exists.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_default' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    /** @return HasMany<OnboardingChecklistTemplateItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OnboardingChecklistTemplateItem::class, 'template_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @param Builder<OnboardingChecklistTemplate> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    // a snapshot: later edits or deletes of the template never touch the checklist
    public function instantiateFor(Employee $employee): EmployeeOnboardingChecklist
    {
        $checklist = EmployeeOnboardingChecklist::create([
            'employee_id' => $employee->id,
            'template_id' => $this->id,
            'template_name' => $this->name,
        ]);

        foreach ($this->items as $templateItem) {
            $checklist->items()->create($templateItem->only(['label', 'kind', 'hr_document_type_id', 'sort_order']));
        }

        return $checklist;
    }
}
