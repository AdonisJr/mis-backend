<?php

namespace Tests\Feature;

use App\Models\ClassroomObservation;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Models\ReviewTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class ReviewQueueTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    private ReviewTemplate $template;

    private ReviewCycle $cycle;

    private Employee $subject;

    private User $headUser;

    private PerformanceReview $subjectReview;

    private PerformanceReview $headReview;

    private PerformanceReview $otherDepartmentReview;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = ReviewTemplate::factory()->withObservations()->withWeights(['60.00', '40.00'])->create();
        $this->cycle = ReviewCycle::factory()->open()->create(['name' => self::CYCLE_NAME]);
        $this->subject = Employee::factory()->create();
        $this->headUser = $this->createEmployeeHeadUser($this->subject);
        $this->subjectReview = $this->createReview($this->subject);
        $this->headReview = $this->createReview($this->headUser->employee);
        $this->otherDepartmentReview = $this->createReview(Employee::factory()->create());
    }

    /** @param  array<string, mixed>  $overrides */
    private function createReview(Employee $employee, array $overrides = []): PerformanceReview
    {
        return PerformanceReview::factory()->create(['review_template_id' => $this->template->id, 'review_cycle_id' => $this->cycle->id, 'employee_id' => $employee->id, ...$overrides]);
    }

    private function queueUrl(PerformanceReview $review, string $suffix = ''): string
    {
        return self::REVIEW_QUEUE_URL.'/'.$review->id.$suffix;
    }

    /** @return list<array{criterion_id: int, score: int}> */
    private function buildFullScores(int $score): array
    {
        return array_map(fn (int $criterionId) => ['criterion_id' => $criterionId, 'score' => $score], $this->listCriterionIds($this->template));
    }

    /** @return array<string, mixed> */
    private function buildObservationPayload(): array
    {
        return ['observed_on' => '2025-06-10', 'observer_name' => 'Ana Reyes', 'class_label' => 'Grade 7 Rizal', 'score' => 4];
    }

    /** @return list<int> */
    private function listQueueIds(User $user, string $query = ''): array
    {
        return array_column($this->actAsUser($user)->getJson(self::REVIEW_QUEUE_URL.$query)->assertOk()->json('performance_reviews'), 'id');
    }

    private function assertQueueRoutesAnswer404(User $user, PerformanceReview $review): void
    {
        $observation = ClassroomObservation::factory()->create(['performance_review_id' => $review->id]);

        $this->actAsUser($user)->getJson($this->queueUrl($review))->assertNotFound();
        $this->actAsUser($user)->putJson($this->queueUrl($review, '/scores'), ['scores' => $this->buildFullScores(3)])->assertNotFound();
        $this->actAsUser($user)->putJson($this->queueUrl($review, '/goals'), ['goals' => ['A goal']])->assertNotFound();
        $this->actAsUser($user)->putJson($this->queueUrl($review, '/submit'))->assertNotFound();
        $this->actAsUser($user)->postJson($this->queueUrl($review, '/observations'), $this->buildObservationPayload())->assertNotFound();
        $this->actAsUser($user)->putJson(self::REVIEW_QUEUE_URL.'/observations/'.$observation->id, $this->buildObservationPayload())->assertNotFound();
        $this->actAsUser($user)->deleteJson(self::REVIEW_QUEUE_URL.'/observations/'.$observation->id)->assertNotFound();

        $this->assertSame(0, $review->scores()->count());
        $this->assertSame(0, $review->goals()->count());
        $this->assertSame('not_started', $review->fresh()->status);
        $this->assertTrue($observation->fresh()->exists);
    }

    public function test_the_head_lists_their_own_department_and_not_their_own_review(): void
    {
        $response = $this->actAsUser($this->headUser)->getJson(self::REVIEW_QUEUE_URL)->assertOk();

        $this->assertSame([$this->subjectReview->id], array_column($response->json('performance_reviews'), 'id'));
        $this->assertSame(self::REVIEW_ROW_KEYS, array_keys($response->json('performance_reviews.0')));
        $this->assertSame(['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 1], $response->json('meta'));
        $this->actAsUser($this->headUser)->getJson($this->queueUrl($this->subjectReview))
            ->assertOk()->assertJsonPath('performance_review.id', $this->subjectReview->id);
    }

    public function test_an_assigned_reviewer_who_is_not_a_head_sees_the_review(): void
    {
        $reviewerUser = $this->createSelfServiceUser();
        $this->otherDepartmentReview->forceFill(['reviewer_employee_id' => $reviewerUser->employee->id])->save();

        $this->assertSame([$this->otherDepartmentReview->id], $this->listQueueIds($reviewerUser));
        $this->actAsUser($reviewerUser)->putJson($this->queueUrl($this->otherDepartmentReview, '/goals'), ['goals' => ['Coach peers']])
            ->assertOk()->assertJsonPath('performance_review.goals.0.body', 'Coach peers');
        $this->assertQueueRoutesAnswer404($reviewerUser, $this->subjectReview);
    }

    public function test_the_head_scores_and_submits_a_review_in_the_department(): void
    {
        $scored = $this->actAsUser($this->headUser)->putJson($this->queueUrl($this->subjectReview, '/scores'), ['scores' => $this->buildFullScores(4)])->assertOk();

        $this->assertSame(self::REVIEW_DETAIL_KEYS, array_keys($scored->json('performance_review')));
        $this->assertSame(['in_review', '4.00'], [$scored->json('performance_review.status'), $scored->json('performance_review.overall_score')]);

        $this->actAsUser($this->headUser)->putJson($this->queueUrl($this->subjectReview, '/submit'))
            ->assertOk()->assertJsonPath('performance_review.status', 'submitted');
        $this->assertSame($this->headUser->id, $this->subjectReview->fresh()->submitted_by_user_id);
        $this->actAsUser($this->headUser)->putJson($this->queueUrl($this->subjectReview, '/scores'), ['scores' => $this->buildFullScores(2)])->assertUnprocessable();
    }

    public function test_another_departments_review_answers_404_on_every_queue_route(): void
    {
        $this->assertQueueRoutesAnswer404($this->headUser, $this->otherDepartmentReview);
    }

    public function test_the_heads_own_review_answers_404_on_every_queue_route(): void
    {
        $this->assertQueueRoutesAnswer404($this->headUser, $this->headReview);
    }

    public function test_a_login_without_an_hr_record_gets_403_on_the_queue(): void
    {
        $unlinkedUser = User::factory()->employee()->create();

        $this->actAsUser($unlinkedUser)->getJson(self::REVIEW_QUEUE_URL)->assertForbidden()->assertExactJson(self::NO_EMPLOYEE_BODY);
        $this->actAsUser($unlinkedUser)->getJson($this->queueUrl($this->subjectReview))->assertForbidden()->assertExactJson(self::NO_EMPLOYEE_BODY);
        $this->actAsUser($unlinkedUser)->putJson($this->queueUrl($this->subjectReview, '/scores'), ['scores' => 'x'])->assertForbidden()->assertExactJson(self::NO_EMPLOYEE_BODY);
    }

    public function test_a_separated_head_gets_an_empty_queue(): void
    {
        $this->headUser->employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED])->save();

        $this->assertSame([], $this->listQueueIds($this->headUser));
        $this->actAsUser($this->headUser)->getJson($this->queueUrl($this->subjectReview))->assertNotFound();
    }

    public function test_queued_observations_can_be_managed_and_stay_inside_the_department(): void
    {
        $created = $this->actAsUser($this->headUser)->postJson($this->queueUrl($this->subjectReview, '/observations'), $this->buildObservationPayload())->assertCreated();
        $observationId = $created->json('performance_review.observations.0.id');

        $this->assertSame(self::REVIEW_OBSERVATION_KEYS, array_keys($created->json('performance_review.observations.0')));
        $this->assertSame($this->headUser->id, $created->json('performance_review.observations.0.recorded_by.id'));
        $this->actAsUser($this->headUser)->putJson(self::REVIEW_QUEUE_URL.'/observations/'.$observationId, [...$this->buildObservationPayload(), 'score' => 5])
            ->assertOk()->assertJsonPath('performance_review.observations.0.score', 5);
        $this->actAsUser($this->headUser)->postJson($this->queueUrl($this->subjectReview, '/observations'), [...$this->buildObservationPayload(), 'observed_on' => today()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['observed_on']);
        $this->actAsUser($this->headUser)->deleteJson(self::REVIEW_QUEUE_URL.'/observations/'.$observationId)->assertOk()->assertJsonCount(0, 'performance_review.observations');
        $this->assertQueueRoutesAnswer404($this->headUser, $this->otherDepartmentReview);
    }

    public function test_the_queue_filters_by_cycle_and_status_and_paginates(): void
    {
        $otherCycleReview = $this->createReview(Employee::factory()->create(['department_id' => $this->subject->department_id]), ['review_cycle_id' => ReviewCycle::factory()->open()->create()->id, 'status' => PerformanceReview::STATUS_IN_REVIEW]);

        $this->assertSame([$this->subjectReview->id, $otherCycleReview->id], $this->listQueueIds($this->headUser));
        $this->assertSame([$otherCycleReview->id], $this->listQueueIds($this->headUser, '?status=in_review'));
        $this->assertSame([$this->subjectReview->id], $this->listQueueIds($this->headUser, '?review_cycle_id='.$this->cycle->id));
        $this->actAsUser($this->headUser)->getJson(self::REVIEW_QUEUE_URL.'?status=done')->assertUnprocessable()->assertJsonValidationErrors(['status']);

        foreach (range(1, 14) as $unused) {
            $this->createReview(Employee::factory()->create(['department_id' => $this->subject->department_id]), ['review_cycle_id' => ReviewCycle::factory()->open()->create()->id]);
        }

        $secondPage = $this->actAsUser($this->headUser)->getJson(self::REVIEW_QUEUE_URL.'?page=2')->assertOk();

        $this->assertSame(['current_page' => 2, 'last_page' => 2, 'per_page' => 15, 'total' => 16], $secondPage->json('meta'));
        $this->assertCount(1, $secondPage->json('performance_reviews'));
    }
}
