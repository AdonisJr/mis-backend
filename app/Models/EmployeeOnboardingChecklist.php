<?php

namespace App\Models;

use Database\Factories\EmployeeOnboardingChecklistFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployeeOnboardingChecklist extends Model
{
    /** @use HasFactory<EmployeeOnboardingChecklistFactory> */
    use HasFactory;

    public const CHECKLIST_EXISTS_MESSAGE = 'The employee already has an onboarding checklist.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['employee_id', 'template_id', 'template_name'];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return HasMany<EmployeeOnboardingChecklistItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(EmployeeOnboardingChecklistItem::class, 'checklist_id')->orderBy('sort_order')->orderBy('id');
    }

    // the items relation must be loaded
    public function countPending(): int
    {
        return $this->items->where('is_done', false)->count();
    }
}
