<?php

namespace Tests\Feature\Concerns;

use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\Position;
use App\Models\ReviewCycle;
use App\Models\ReviewCycleTemplate;
use App\Models\ReviewTemplate;
use App\Models\SchoolYear;
use Illuminate\Support\Facades\DB;

trait InteractsWithPerformance
{
    use InteractsWithSelfService;

    private const REVIEW_TEMPLATES_URL = self::HR_URL.'/review-templates';

    private const REVIEW_CYCLES_URL = self::HR_URL.'/review-cycles';

    private const PERFORMANCE_REVIEWS_URL = self::HR_URL.'/performance-reviews';

    private const REVIEW_OBSERVATIONS_URL = self::HR_URL.'/review-observations';

    private const OWN_REVIEWS_URL = self::ME_URL.'/reviews';

    private const REVIEW_QUEUE_URL = self::ME_URL.'/review-queue';

    private const CYCLE_NAME = 'Midyear 2091';

    private const SCALE_LABELS = ['Poor', 'Fair', 'Satisfactory', 'Very satisfactory', 'Outstanding'];

    private const REVIEW_TEMPLATE_KEYS = ['id', 'name', 'applies_to', 'scale_labels', 'has_observations', 'is_active', 'is_frozen', 'sections', 'created_at', 'updated_at'];

    private const REVIEW_SECTION_KEYS = ['id', 'title', 'sort_order', 'criteria'];

    private const REVIEW_CRITERION_KEYS = ['id', 'description', 'weight', 'sort_order'];

    private const REVIEW_CYCLE_KEYS = ['id', 'name', 'school_year', 'period', 'start_date', 'due_date', 'status', 'opened_at', 'closed_at', 'review_count', 'submitted_count', 'assignments', 'created_at', 'updated_at'];

    private const REVIEW_ASSIGNMENT_KEYS = ['id', 'review_template', 'position', 'employment_type'];

    private const REVIEW_PROGRESS_KEYS = ['department', 'total', 'not_started', 'in_review', 'submitted', 'acknowledged'];

    private const REVIEW_ROW_KEYS = ['id', 'cycle', 'employee', 'reviewer', 'template', 'status', 'overall_score', 'rating_label', 'submitted_at', 'acknowledged_at', 'created_at', 'updated_at'];

    private const REVIEW_DETAIL_KEYS = [
        ...self::REVIEW_ROW_KEYS,
        'scale_labels', 'has_observations', 'sections', 'goals', 'observations', 'acknowledgment_method', 'employee_comment', 'allowed_actions', 'events',
    ];

    private const OWN_REVIEW_KEYS = [
        ...self::REVIEW_ROW_KEYS,
        'scale_labels', 'has_observations', 'sections', 'goals', 'observations', 'acknowledgment_method', 'employee_comment', 'can_acknowledge',
    ];

    private const REVIEW_OBSERVATION_KEYS = ['id', 'observed_on', 'observer_name', 'class_label', 'score', 'notes', 'recorded_by', 'created_at', 'updated_at'];

    private const REVIEW_EVENT_KEYS = ['id', 'action', 'from_status', 'to_status', 'reviewer', 'note', 'actor', 'created_at'];

    private const REVIEW_CYCLE_ASSIGNMENT_ERROR = 'Each position and employment type can be mapped once.';

    private const PERFORMANCE_HR_ROUTES = [
        'GET review-templates', 'POST review-templates', 'GET review-templates/{id}', 'PUT review-templates/{id}', 'DELETE review-templates/{id}',
        'PUT review-templates/{id}/deactivate', 'PUT review-templates/{id}/reactivate', 'POST review-templates/{id}/copy',
        'GET review-cycles', 'POST review-cycles', 'GET review-cycles/{id}', 'PUT review-cycles/{id}', 'DELETE review-cycles/{id}',
        'PUT review-cycles/{id}/open', 'PUT review-cycles/{id}/close',
        'GET performance-reviews', 'GET performance-reviews/{id}', 'PUT performance-reviews/{id}/scores', 'PUT performance-reviews/{id}/goals',
        'PUT performance-reviews/{id}/submit', 'PUT performance-reviews/{id}/reopen', 'PUT performance-reviews/{id}/acknowledge', 'PUT performance-reviews/{id}/reviewer',
        'GET employees/{id}/performance-reviews', 'POST performance-reviews/{id}/observations', 'PUT review-observations/{id}', 'DELETE review-observations/{id}',
    ];

    private const PERFORMANCE_ME_ROUTES = [
        'GET api/mis/me/reviews', 'GET api/mis/me/reviews/{id}', 'PUT api/mis/me/reviews/{id}/acknowledge',
        'GET api/mis/me/review-queue', 'GET api/mis/me/review-queue/{id}', 'PUT api/mis/me/review-queue/{id}/scores', 'PUT api/mis/me/review-queue/{id}/goals',
        'PUT api/mis/me/review-queue/{id}/submit', 'POST api/mis/me/review-queue/{id}/observations',
        'PUT api/mis/me/review-queue/observations/{id}', 'DELETE api/mis/me/review-queue/observations/{id}',
    ];

    private ?string $performanceHrToken = null;

    // the guard keeps the first resolved user for the whole test, so every switch starts from clean guards
    private function actAsPerformanceHr(): static
    {
        $this->app->make('auth')->forgetGuards();
        $this->performanceHrToken ??= $this->createHrToken();

        return $this->withToken($this->performanceHrToken);
    }

    /** @param  list<string>  $weights */
    private function createWeightedTemplate(array $weights): ReviewTemplate
    {
        return ReviewTemplate::factory()->withWeights($weights)->create();
    }

    // every active employee needs a position mapped to the template, or the open route answers 422
    private function openCycleFor(ReviewTemplate $template): ReviewCycle
    {
        $cycle = ReviewCycle::factory()->create(['name' => self::CYCLE_NAME]);
        Employee::active()->whereNull('position_id')->update(['position_id' => Position::factory()->create()->id]);

        foreach (Employee::active()->distinct()->pluck('position_id') as $positionId) {
            ReviewCycleTemplate::factory()->create(['review_cycle_id' => $cycle->id, 'review_template_id' => $template->id, 'position_id' => $positionId]);
        }

        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/'.$cycle->id.'/open')->assertOk();

        return $cycle->fresh();
    }

    private function scoreEveryCriterion(PerformanceReview $review, int $score): void
    {
        $scoreRows = $review->template->criteria()->pluck('review_template_criteria.id')
            ->map(fn (int $criterionId) => ['criterion_id' => $criterionId, 'score' => $score])
            ->all();

        $this->actAsPerformanceHr()->putJson(self::PERFORMANCE_REVIEWS_URL.'/'.$review->id.'/scores', ['scores' => $scoreRows])->assertOk();
    }

    /** @return list<int> the ids of the template criteria in order */
    private function listCriterionIds(ReviewTemplate $template): array
    {
        return $template->criteria()->orderBy('review_template_criteria.id')->pluck('review_template_criteria.id')->all();
    }

    private function countQueriesWithoutTokens(): int
    {
        // Sanctum writes the token's last_used_at only on the first request, so token queries are left out of the comparison
        return collect(DB::getQueryLog())->reject(fn (array $loggedQuery) => str_contains($loggedQuery['query'], 'personal_access_tokens'))->count();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildTemplatePayload(array $overrides = []): array
    {
        return [
            'name' => 'Classroom Teachers Review',
            'applies_to' => 'Classroom teachers',
            'scale_labels' => self::SCALE_LABELS,
            'has_observations' => true,
            'sections' => [
                ['title' => 'Instruction', 'criteria' => [
                    ['description' => 'Plans lessons', 'weight' => '60.00'],
                    ['description' => 'Delivers lessons', 'weight' => '40.00'],
                ]],
            ],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildCyclePayload(ReviewTemplate $template, Position $position, array $overrides = []): array
    {
        return [
            'name' => self::CYCLE_NAME,
            'school_year_id' => SchoolYear::factory()->create()->id,
            'period' => 'Midyear',
            'start_date' => '2091-01-05',
            'due_date' => '2091-01-31',
            'assignments' => [['review_template_id' => $template->id, 'position_id' => $position->id, 'employment_type' => null]],
            ...$overrides,
        ];
    }
}
