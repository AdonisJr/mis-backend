<?php

namespace App\Http\Resources;

use App\Models\PerformanceReview;
use App\Models\PerformanceReviewEvent;
use Illuminate\Http\Request;

/**
 * @mixin PerformanceReview
 */
class PerformanceReviewDetailResource extends PerformanceReviewResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'scale_labels' => $this->template->scale_labels,
            'has_observations' => $this->template->has_observations,
            'sections' => $this->buildSections(),
            'goals' => $this->goals->map(fn ($goal) => ['id' => $goal->id, 'body' => $goal->body, 'sort_order' => $goal->sort_order])->all(),
            'observations' => ClassroomObservationResource::collection($this->observations)->resolve($request),
            'acknowledgment_method' => $this->acknowledgment_method,
            'employee_comment' => $this->employee_comment,
            'allowed_actions' => $this->listAllowedActions(),
            'events' => $this->events->map(fn (PerformanceReviewEvent $event) => [
                'id' => $event->id,
                'action' => $event->action,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'reviewer' => $event->reviewer ? ['id' => $event->reviewer->id, 'last_name' => $event->reviewer->last_name, 'first_name' => $event->reviewer->first_name] : null,
                'note' => $event->note,
                'actor' => ['id' => $event->user->id, 'name' => $event->user->name],
                'created_at' => $event->created_at,
            ])->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function buildSections(): array
    {
        $scoresByCriterion = $this->scores->keyBy('review_template_criterion_id');

        return $this->template->sections->map(fn ($section) => [
            'id' => $section->id,
            'title' => $section->title,
            'criteria' => $section->criteria->map(fn ($criterion) => [
                'id' => $criterion->id,
                'description' => $criterion->description,
                'weight' => $criterion->weight,
                'score' => $scoresByCriterion->get($criterion->id)?->score,
                'comment' => $scoresByCriterion->get($criterion->id)?->comment,
            ])->all(),
        ])->all();
    }
}
