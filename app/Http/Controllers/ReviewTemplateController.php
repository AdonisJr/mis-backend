<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveReviewTemplateRequest;
use App\Http\Resources\ReviewTemplateResource;
use App\Models\Employee;
use App\Models\ReviewTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ReviewTemplateController extends Controller
{
    private const TEMPLATE_FIELDS = ['name', 'applies_to', 'scale_labels', 'has_observations'];

    public function listTemplates(): JsonResponse
    {
        $templates = $this->buildTemplateQuery()->orderBy('name')->orderBy('id')->get();

        return response()->json(['review_templates' => ReviewTemplateResource::collection($templates)]);
    }

    public function showTemplate(int $id): JsonResponse
    {
        return response()->json(['review_template' => ReviewTemplateResource::make($this->buildTemplateQuery()->findOrFail($id))]);
    }

    public function createTemplate(SaveReviewTemplateRequest $request): JsonResponse
    {
        $templateId = DB::transaction(function () use ($request) {
            $this->rejectDuplicateName($request->validated('name'), null);
            $template = ReviewTemplate::create($request->safe()->only(self::TEMPLATE_FIELDS));
            $this->saveSections($template, $request);

            return $template->id;
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['review_template' => ReviewTemplateResource::make($this->buildTemplateQuery()->findOrFail($templateId))], Response::HTTP_CREATED);
    }

    public function updateTemplate(SaveReviewTemplateRequest $request, int $id): JsonResponse
    {
        ReviewTemplate::findOrFail($id);
        DB::transaction(function () use ($request, $id) {
            $lockedTemplate = ReviewTemplate::lockForUpdate()->findOrFail($id);
            $this->rejectFrozen($lockedTemplate);
            $this->rejectDuplicateName($request->validated('name'), $id);
            $lockedTemplate->fill($request->safe()->only(self::TEMPLATE_FIELDS))->save();
            $lockedTemplate->sections()->delete();
            $this->saveSections($lockedTemplate, $request);
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['review_template' => ReviewTemplateResource::make($this->buildTemplateQuery()->findOrFail($id))]);
    }

    public function deleteTemplate(int $id): Response
    {
        ReviewTemplate::findOrFail($id);
        DB::transaction(function () use ($id) {
            $lockedTemplate = ReviewTemplate::lockForUpdate()->findOrFail($id);
            $this->rejectFrozen($lockedTemplate);

            if ($lockedTemplate->isMapped()) {
                throw ValidationException::withMessages(['review_template' => ReviewTemplate::MAPPED_MESSAGE]);
            }

            $lockedTemplate->delete();
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    public function deactivateTemplate(int $id): JsonResponse
    {
        return $this->saveActiveState($id, false);
    }

    public function reactivateTemplate(int $id): JsonResponse
    {
        return $this->saveActiveState($id, true);
    }

    /** @return Builder<ReviewTemplate> */
    private function buildTemplateQuery(): Builder
    {
        return ReviewTemplate::with('sections.criteria')->withExists('reviews');
    }

    private function saveActiveState(int $id, bool $isActive): JsonResponse
    {
        $template = ReviewTemplate::findOrFail($id);
        $template->forceFill(['is_active' => $isActive])->save();

        return response()->json(['review_template' => ReviewTemplateResource::make($this->buildTemplateQuery()->findOrFail($id))]);
    }

    private function rejectFrozen(ReviewTemplate $lockedTemplate): void
    {
        if ($lockedTemplate->reviews()->exists()) {
            throw ValidationException::withMessages(['review_template' => ReviewTemplate::FROZEN_MESSAGE]);
        }
    }

    // re-checked under the transaction, because two requests can pass the request-level check together
    private function rejectDuplicateName(string $name, ?int $ownId): void
    {
        $isTaken = ReviewTemplate::withSameName($name)
            ->when($ownId !== null, fn ($query) => $query->where('id', '!=', $ownId))
            ->lockForUpdate()
            ->exists();

        if ($isTaken) {
            throw ValidationException::withMessages(['name' => ReviewTemplate::DUPLICATE_NAME_MESSAGE]);
        }
    }

    private function saveSections(ReviewTemplate $template, SaveReviewTemplateRequest $request): void
    {
        foreach ($request->buildSectionAttributes() as $sectionAttributes) {
            $section = $template->sections()->create(['title' => $sectionAttributes['title'], 'sort_order' => $sectionAttributes['sort_order']]);
            $section->criteria()->createMany($sectionAttributes['criteria']);
        }
    }
}
