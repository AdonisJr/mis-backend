<?php

namespace App\Models;

use Database\Factories\OnboardingChecklistTemplateItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnboardingChecklistTemplateItem extends Model
{
    /** @use HasFactory<OnboardingChecklistTemplateItemFactory> */
    use HasFactory;

    public const KIND_DOCUMENT = 'document';

    public const KINDS = [self::KIND_DOCUMENT, 'government_id', 'contract', 'card', 'login', 'orientation', 'task'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['label', 'kind', 'hr_document_type_id', 'sort_order'];

    /** @return BelongsTo<OnboardingChecklistTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(OnboardingChecklistTemplate::class, 'template_id');
    }

    /** @return BelongsTo<HrDocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(HrDocumentType::class, 'hr_document_type_id');
    }
}
