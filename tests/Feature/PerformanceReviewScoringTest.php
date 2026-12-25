<?php

namespace Tests\Feature;

use App\Models\ClassroomObservation;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Models\ReviewTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class PerformanceReviewScoringTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    private const SCORE_FIXTURE_PATH = __DIR__.'/../Fixtures/performance-score.json';

    private ReviewTemplate $template;

    private ReviewCycle $cycle;

    /** @var list<int> */
    private array $criterionIds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = ReviewTemplate::factory()->withObservations()->withWeights(['60.00', '40.00'])->create();
        $this->cycle = ReviewCycle::factory()->open()->create(['name' => self::CYCLE_NAME]);
        $this->criterionIds = $this->listCriterionIds($this->template);
    }

    /** @param  array<string, mixed>  $overrides */
    private function createReview(array $overrides = []): PerformanceReview
    {
        return PerformanceReview::factory()->create(['review_template_id' => $this->template->id, 'review_cycle_id' => $this->cycle->id, ...$overrides]);
    }

    private function reviewUrl(PerformanceReview $review, string $suffix = ''): string
    {
        return self::PERFORMANCE_REVIEWS_URL.'/'.$review->id.$suffix;
    }

    /** @return array<string, mixed> */
    private function buildObservationPayload(array $overrides = []): array
    {
        return ['observed_on' => '2025-06-10', 'observer_name' => 'Ana Reyes', 'class_label' => 'Grade 7 Rizal', 'score' => 4, 'notes' => 'Engaged class', ...$overrides];
    }

    public function test_partial_scores_start_the_review_and_leave_the_overall_score_empty(): void
    {
        $review = $this->createReview();

        $response = $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $this->criterionIds[0], 'score' => 4, 'comment' => 'Solid']]])->assertOk();

        $this->assertSame(self::REVIEW_DETAIL_KEYS, array_keys($response->json('performance_review')));
        $this->assertSame(['in_review', null, null], [$response->json('performance_review.status'), $response->json('performance_review.overall_score'), $response->json('performance_review.rating_label')]);
        $this->assertSame([4, null], [$response->json('performance_review.sections.0.criteria.0.score'), $response->json('performance_review.sections.0.criteria.1.score')]);
        $this->assertSame('Solid', $response->json('performance_review.sections.0.criteria.0.comment'));
        $this->assertSame(['start'], array_column($response->json('performance_review.events'), 'action'));
        $this->assertSame(self::REVIEW_EVENT_KEYS, array_keys($response->json('performance_review.events.0')));
        $this->assertSame(['not_started', 'in_review'], [$response->json('performance_review.events.0.from_status'), $response->json('performance_review.events.0.to_status')]);
    }

    public function test_complete_scores_store_the_overall_score_and_band_of_every_fixture_case(): void
    {
        $fixture = json_decode(file_get_contents(self::SCORE_FIXTURE_PATH), true, flags: JSON_THROW_ON_ERROR);

        foreach ($fixture['score_cases'] as $scoreCase) {
            $template = ReviewTemplate::factory()->withWeights(array_column($scoreCase['criteria'], 'weight'))->create();
            $review = $this->createReview(['review_template_id' => $template->id]);
            $scoreRows = [];

            foreach ($this->listCriterionIds($template) as $position => $criterionId) {
                $scoreRows[] = ['criterion_id' => $criterionId, 'score' => $scoreCase['criteria'][$position]['score']];
            }

            $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => $scoreRows])
                ->assertOk()
                ->assertJsonPath('performance_review.overall_score', $scoreCase['overall_score'])
                ->assertJsonPath('performance_review.rating_label', $scoreCase['rating_label']);
            $this->assertSame($scoreCase['overall_score'], $review->fresh()->overall_score, $scoreCase['name']);
        }
    }

    public function test_invalid_scores_are_rejected_and_nothing_is_saved(): void
    {
        $review = $this->createReview();
        $foreignCriterionId = $this->listCriterionIds($this->createWeightedTemplate(['100.00']))[0];

        foreach ([0, 6, 'x'] as $badScore) {
            $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $this->criterionIds[0], 'score' => $badScore]]])
                ->assertUnprocessable()->assertJsonValidationErrors(['scores.0.score']);
        }

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $foreignCriterionId, 'score' => 3]]])
            ->assertUnprocessable()->assertJsonPath('errors.scores.0', 'The criterion is not part of this review template.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $this->criterionIds[0], 'score' => 3], ['criterion_id' => $this->criterionIds[0], 'score' => 4]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['scores.0.criterion_id']);
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $this->criterionIds[0], 'score' => 3, 'comment' => str_repeat('a', 1001)]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['scores.0.comment']);

        $this->assertSame(0, $review->scores()->count());
        $this->assertSame('not_started', $review->fresh()->status);
    }

    public function test_goals_replace_as_a_whole_and_the_first_write_starts_the_review(): void
    {
        $review = $this->createReview();

        $first = $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/goals'), ['goals' => ['Improve lesson plans', 'Mentor a new teacher']])->assertOk();

        $this->assertSame('in_review', $first->json('performance_review.status'));
        $this->assertSame(['Improve lesson plans', 'Mentor a new teacher'], array_column($first->json('performance_review.goals'), 'body'));
        $this->assertSame([1, 2], array_column($first->json('performance_review.goals'), 'sort_order'));

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/goals'), ['goals' => ['Only one']])->assertOk()->assertJsonCount(1, 'performance_review.goals');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/goals'), ['goals' => []])->assertOk()->assertJsonCount(0, 'performance_review.goals');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/goals'), ['goals' => array_fill(0, 21, 'Goal')])->assertUnprocessable()->assertJsonValidationErrors(['goals']);
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/goals'), [])->assertUnprocessable()->assertJsonValidationErrors(['goals']);
        $this->assertSame(['start'], $review->events()->pluck('action')->all());
    }

    public function test_observations_can_be_created_updated_and_deleted_on_an_observation_template(): void
    {
        $review = $this->createReview();

        $created = $this->actAsPerformanceHr()->postJson($this->reviewUrl($review, '/observations'), $this->buildObservationPayload())->assertCreated();
        $observationId = $created->json('performance_review.observations.0.id');

        $this->assertSame(self::REVIEW_OBSERVATION_KEYS, array_keys($created->json('performance_review.observations.0')));
        $this->assertSame('in_review', $created->json('performance_review.status'));
        $this->assertNull($created->json('performance_review.overall_score'));

        $this->actAsPerformanceHr()->putJson(self::REVIEW_OBSERVATIONS_URL.'/'.$observationId, $this->buildObservationPayload(['score' => 5, 'notes' => null]))
            ->assertOk()
            ->assertJsonPath('performance_review.observations.0.score', 5)
            ->assertJsonPath('performance_review.observations.0.notes', null);
        $this->actAsPerformanceHr()->deleteJson(self::REVIEW_OBSERVATIONS_URL.'/'.$observationId)->assertOk()->assertJsonCount(0, 'performance_review.observations');
        $this->actAsPerformanceHr()->putJson(self::REVIEW_OBSERVATIONS_URL.'/'.$observationId, $this->buildObservationPayload())->assertNotFound();
    }

    public function test_observations_need_a_template_that_takes_them_and_a_date_up_to_today(): void
    {
        $plainTemplate = ReviewTemplate::factory()->withWeights(['100.00'])->create();
        $plainReview = $this->createReview(['review_template_id' => $plainTemplate->id]);
        $review = $this->createReview();

        $this->actAsPerformanceHr()->postJson($this->reviewUrl($plainReview, '/observations'), $this->buildObservationPayload())
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'This review template does not take classroom observations.');
        $this->assertSame('not_started', $plainReview->fresh()->status);

        $this->actAsPerformanceHr()->postJson($this->reviewUrl($review, '/observations'), $this->buildObservationPayload(['observed_on' => today()->toDateString()]))->assertCreated();
        $this->actAsPerformanceHr()->postJson($this->reviewUrl($review, '/observations'), $this->buildObservationPayload(['observed_on' => today()->addDay()->toDateString()]))
            ->assertUnprocessable()->assertJsonValidationErrors(['observed_on']);
        $this->actAsPerformanceHr()->postJson($this->reviewUrl($review, '/observations'), $this->buildObservationPayload(['score' => 6]))->assertUnprocessable()->assertJsonValidationErrors(['score']);
    }

    public function test_writes_in_a_closed_cycle_answer_422(): void
    {
        $review = $this->createReview(['review_cycle_id' => ReviewCycle::factory()->closed()->create()->id]);

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $this->criterionIds[0], 'score' => 3]]])
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'The review cycle is not open.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/goals'), ['goals' => ['A goal']])->assertUnprocessable();
        $this->actAsPerformanceHr()->postJson($this->reviewUrl($review, '/observations'), $this->buildObservationPayload())->assertUnprocessable();

        $this->assertSame([0, 0, 0], [$review->scores()->count(), $review->goals()->count(), $review->observations()->count()]);
        $this->assertSame('not_started', $review->fresh()->status);
    }

    public function test_writes_after_submit_answer_422(): void
    {
        $review = $this->createReview(['status' => PerformanceReview::STATUS_SUBMITTED, 'overall_score' => '3.00', 'rating_label' => 'Satisfactory']);

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $this->criterionIds[0], 'score' => 3]]])
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'A submitted or acknowledged review cannot change.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/goals'), ['goals' => ['A goal']])->assertUnprocessable();
        $this->actAsPerformanceHr()->postJson($this->reviewUrl($review, '/observations'), $this->buildObservationPayload())->assertUnprocessable();
        $this->assertSame(0, $review->scores()->count());
    }

    public function test_an_hr_user_who_is_the_reviewee_gets_403_on_every_write(): void
    {
        $hrUser = User::factory()->hr()->create(['email' => 'selfreview@school.test']);
        $review = $this->createReview(['employee_id' => Employee::factory()->linkedTo($hrUser)->create()->id]);
        $observation = ClassroomObservation::factory()->create(['performance_review_id' => $this->createReview()->id]);
        $this->app->make('auth')->forgetGuards();
        $hrToken = $this->createTokenFor($hrUser);
        $ownMessage = ['message' => 'You cannot score or change your own performance review.'];

        $this->withToken($hrToken)->putJson($this->reviewUrl($review, '/scores'), ['scores' => [['criterion_id' => $this->criterionIds[0], 'score' => 5]]])->assertForbidden()->assertExactJson($ownMessage);
        $this->withToken($hrToken)->putJson($this->reviewUrl($review, '/goals'), ['goals' => ['A goal']])->assertForbidden()->assertExactJson($ownMessage);
        $this->withToken($hrToken)->putJson($this->reviewUrl($review, '/submit'))->assertForbidden()->assertExactJson($ownMessage);
        $this->withToken($hrToken)->postJson($this->reviewUrl($review, '/observations'), $this->buildObservationPayload())->assertForbidden()->assertExactJson($ownMessage);
        $this->withToken($hrToken)->putJson($this->reviewUrl($review, '/reviewer'), ['reviewer_employee_id' => null])->assertForbidden();
        $this->withToken($hrToken)->putJson($this->reviewUrl($review, '/scores'), ['scores' => 'x'])->assertForbidden();
        $this->withToken($hrToken)->getJson($this->reviewUrl($review))->assertOk();
        $this->withToken($hrToken)->putJson(self::PERFORMANCE_REVIEWS_URL.'/999999/scores', [])->assertNotFound();

        $this->assertSame(0, $review->scores()->count());
        $this->assertSame('not_started', $review->fresh()->status);
        $this->assertTrue($observation->fresh()->exists);
    }

    public function test_the_list_filters_by_cycle_department_status_employee_and_reviewer(): void
    {
        $department = Department::factory()->create();
        $reviewer = Employee::factory()->create();
        $first = $this->createReview(['employee_id' => Employee::factory()->create(['department_id' => $department->id])->id, 'reviewer_employee_id' => $reviewer->id]);
        $second = $this->createReview(['status' => PerformanceReview::STATUS_IN_REVIEW]);
        $otherCycleReview = $this->createReview(['review_cycle_id' => ReviewCycle::factory()->open()->create()->id]);

        $all = $this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL)->assertOk();

        $this->assertSame([$first->id, $second->id, $otherCycleReview->id], array_column($all->json('performance_reviews'), 'id'));
        $this->assertSame(self::REVIEW_ROW_KEYS, array_keys($all->json('performance_reviews.0')));
        $this->assertSame(['id', 'employee_no', 'last_name', 'first_name', 'department'], array_keys($all->json('performance_reviews.0.employee')));
        $this->assertSame(['id', 'employee_no', 'last_name', 'first_name'], array_keys($all->json('performance_reviews.0.reviewer')));
        $this->assertSame(['id', 'name', 'period', 'start_date', 'status'], array_keys($all->json('performance_reviews.0.cycle')));
        $this->assertSame(['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 3], $all->json('meta'));

        $this->assertSame([$first->id, $second->id], $this->listReviewIds('?review_cycle_id='.$this->cycle->id));
        $this->assertSame([$first->id], $this->listReviewIds('?department_id='.$department->id));
        $this->assertSame([$second->id], $this->listReviewIds('?status=in_review'));
        $this->assertSame([$second->id], $this->listReviewIds('?employee_id='.$second->employee_id));
        $this->assertSame([$second->id, $otherCycleReview->id], $this->listReviewIds('?needs_reviewer=1'));
        $this->assertSame([$first->id], $this->listReviewIds('?needs_reviewer=0'));
        $this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL.'?status=done')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    /** @return list<int> */
    private function listReviewIds(string $query): array
    {
        return array_column($this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL.$query)->assertOk()->json('performance_reviews'), 'id');
    }

    public function test_the_detail_shows_the_template_sections_and_the_allowed_actions(): void
    {
        $review = $this->createReview();

        $response = $this->actAsPerformanceHr()->getJson($this->reviewUrl($review))->assertOk();

        $this->assertSame(['performance_review'], array_keys($response->json()));
        $this->assertSame(self::REVIEW_DETAIL_KEYS, array_keys($response->json('performance_review')));
        $this->assertSame(['id', 'title', 'criteria'], array_keys($response->json('performance_review.sections.0')));
        $this->assertSame(['id', 'description', 'weight', 'score', 'comment'], array_keys($response->json('performance_review.sections.0.criteria.0')));
        $this->assertSame(['60.00', '40.00'], array_column($response->json('performance_review.sections.0.criteria'), 'weight'));
        $this->assertSame(self::SCALE_LABELS, $response->json('performance_review.scale_labels'));
        $this->assertSame(['score', 'goals', 'observe', 'reassign'], $response->json('performance_review.allowed_actions'));
        $this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL.'/999999')->assertNotFound();
    }

    public function test_an_employees_review_history_runs_oldest_cycle_first(): void
    {
        $employee = Employee::factory()->create();
        $laterCycle = ReviewCycle::factory()->open()->create(['start_date' => '2090-09-01']);
        $earlierCycle = ReviewCycle::factory()->closed()->create(['start_date' => '2090-01-01']);
        $laterReview = $this->createReview(['employee_id' => $employee->id, 'review_cycle_id' => $laterCycle->id]);
        $earlierReview = $this->createReview(['employee_id' => $employee->id, 'review_cycle_id' => $earlierCycle->id, 'status' => PerformanceReview::STATUS_ACKNOWLEDGED]);
        $this->createReview();

        $response = $this->actAsPerformanceHr()->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/performance-reviews')->assertOk();

        $this->assertSame(['performance_reviews'], array_keys($response->json()));
        $this->assertSame([$earlierReview->id, $laterReview->id], array_column($response->json('performance_reviews'), 'id'));
        $this->assertSame(self::REVIEW_ROW_KEYS, array_keys($response->json('performance_reviews.0')));
        $this->actAsPerformanceHr()->getJson(self::HR_EMPLOYEES_URL.'/999999/performance-reviews')->assertNotFound();
    }

    public function test_the_list_query_count_is_the_same_for_2_and_20_rows(): void
    {
        $department = Department::factory()->create(['head_employee_id' => Employee::factory()->create()->id]);
        $this->createReview(['employee_id' => Employee::factory()->create(['department_id' => $department->id])->id, 'reviewer_employee_id' => Employee::factory()->create()->id]);
        $this->createReview(['employee_id' => Employee::factory()->create(['department_id' => $department->id])->id, 'reviewer_employee_id' => Employee::factory()->create()->id]);
        $this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL)->assertOk();

        DB::enableQueryLog();
        $this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL)->assertOk()->assertJsonCount(2, 'performance_reviews');
        $smallCount = $this->countQueriesWithoutTokens();

        foreach (range(1, 18) as $unused) {
            $this->createReview(['employee_id' => Employee::factory()->create(['department_id' => $department->id])->id, 'reviewer_employee_id' => Employee::factory()->create()->id]);
        }

        DB::flushQueryLog();
        $this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL.'?page=1')->assertOk()->assertJsonCount(15, 'performance_reviews');

        $this->assertSame($smallCount, $this->countQueriesWithoutTokens());
    }
}
