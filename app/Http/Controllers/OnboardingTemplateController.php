<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveOnboardingTemplateRequest;
use App\Http\Resources\OnboardingTemplateResource;
use App\Models\Employee;
use App\Models\OnboardingChecklistTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class OnboardingTemplateController extends Controller
{
    private const RELATIONS = ['items.documentType'];

    public function listTemplates(): JsonResponse
    {
        $templates = OnboardingChecklistTemplate::with(self::RELATIONS)->orderBy('name')->orderBy('id')->get();

        return response()->json(['onboarding_templates' => OnboardingTemplateResource::collection($templates)]);
    }

    public function createTemplate(SaveOnboardingTemplateRequest $request): JsonResponse
    {
        $template = DB::transaction(function () use ($request) {
            $this->rejectDuplicateName($request->validated('name'), null);

            return $this->saveTemplate(new OnboardingChecklistTemplate, $request);
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['onboarding_template' => OnboardingTemplateResource::make($template->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateTemplate(SaveOnboardingTemplateRequest $request, int $id): JsonResponse
    {
        OnboardingChecklistTemplate::findOrFail($id);
        $template = DB::transaction(function () use ($request, $id) {
            $lockedTemplate = OnboardingChecklistTemplate::lockForUpdate()->findOrFail($id);
            $this->rejectDuplicateName($request->validated('name'), $id);
            $lockedTemplate->items()->delete();

            return $this->saveTemplate($lockedTemplate, $request);
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['onboarding_template' => OnboardingTemplateResource::make($template->load(self::RELATIONS))]);
    }

    public function setDefaultTemplate(int $id): JsonResponse
    {
        OnboardingChecklistTemplate::findOrFail($id);
        $template = DB::transaction(function () use ($id) {
            OnboardingChecklistTemplate::where('is_default', true)->lockForUpdate()->get();
            $lockedTemplate = OnboardingChecklistTemplate::lockForUpdate()->findOrFail($id);
            OnboardingChecklistTemplate::where('id', '!=', $id)->where('is_default', true)->update(['is_default' => false]);
            $lockedTemplate->forceFill(['is_default' => true])->save();

            return $lockedTemplate;
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['onboarding_template' => OnboardingTemplateResource::make($template->load(self::RELATIONS))]);
    }

    public function deleteTemplate(int $id): Response
    {
        OnboardingChecklistTemplate::findOrFail($id)->delete();

        return response()->noContent();
    }

    // re-checked under the transaction, because two requests can pass the request-level check together
    private function rejectDuplicateName(string $name, ?int $ownId): void
    {
        $isTaken = OnboardingChecklistTemplate::withSameName($name)
            ->when($ownId !== null, fn ($query) => $query->where('id', '!=', $ownId))
            ->lockForUpdate()
            ->exists();

        if ($isTaken) {
            throw ValidationException::withMessages(['name' => OnboardingChecklistTemplate::DUPLICATE_NAME_MESSAGE]);
        }
    }

    private function saveTemplate(OnboardingChecklistTemplate $template, SaveOnboardingTemplateRequest $request): OnboardingChecklistTemplate
    {
        $template->fill(['name' => $request->validated('name')])->save();
        $template->items()->createMany($request->buildItemAttributes());

        return $template;
    }
}
