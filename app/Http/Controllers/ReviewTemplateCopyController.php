<?php

namespace App\Http\Controllers;

use App\Http\Requests\CopyReviewTemplateRequest;
use App\Http\Resources\ReviewTemplateResource;
use App\Models\Employee;
use App\Models\ReviewTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ReviewTemplateCopyController extends Controller
{
    public function copyTemplate(CopyReviewTemplateRequest $request, int $id): JsonResponse
    {
        $source = ReviewTemplate::with('sections.criteria')->findOrFail($id);
        $copyId = DB::transaction(function () use ($request, $source) {
            $copy = ReviewTemplate::create([
                ...$source->only(['applies_to', 'scale_labels', 'has_observations']),
                'name' => $request->validated('name'),
            ]);

            foreach ($source->sections as $sourceSection) {
                $section = $copy->sections()->create($sourceSection->only(['title', 'sort_order']));
                $section->criteria()->createMany($sourceSection->criteria->map->only(['description', 'weight', 'sort_order'])->all());
            }

            return $copy->id;
        }, Employee::TRANSACTION_ATTEMPTS);

        $copy = ReviewTemplate::with('sections.criteria')->withExists('reviews')->findOrFail($copyId);

        return response()->json(['review_template' => ReviewTemplateResource::make($copy)], Response::HTTP_CREATED);
    }
}
