<?php

namespace App\Models;

use Database\Factories\EmployeeOnboardingChecklistItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeOnboardingChecklistItem extends Model
{
    /** @use HasFactory<EmployeeOnboardingChecklistItemFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['label', 'kind', 'hr_document_type_id', 'sort_order'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_done' => 'boolean',
            'done_on' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<EmployeeOnboardingChecklist, $this> */
    public function checklist(): BelongsTo
    {
        return $this->belongsTo(EmployeeOnboardingChecklist::class, 'checklist_id');
    }

    /** @return BelongsTo<HrDocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(HrDocumentType::class, 'hr_document_type_id');
    }

    /** @return BelongsTo<User, $this> */
    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by_user_id');
    }

    // the actor marks the item done today; null marks it pending again
    public function markDone(?User $actor): void
    {
        $this->forceFill([
            'is_done' => $actor !== null,
            'done_on' => $actor === null ? null : today(),
            'done_by_user_id' => $actor?->id,
        ])->save();
    }
}
