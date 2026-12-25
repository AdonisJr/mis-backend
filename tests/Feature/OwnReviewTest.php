<?php

namespace Tests\Feature;

use App\Models\ClassroomObservation;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\PerformanceReviewGoal;
use App\Models\PerformanceReviewScore;
use App\Models\ReviewCycle;
use App\Models\ReviewTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class OwnReviewTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    private ReviewTemplate $template;

    private User $employeeUser;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = ReviewTemplate::factory()->withObservations()->withWeights(['60.00', '40.00'])->create();
        $this->employeeUser = User::factory()->employee()->create();
        $this->employee = Employee::factory()->linkedTo($this->employeeUser)->create();
    }

    /** @param  array<string, mixed>  $overrides */
    private function createReview(array $overrides = []): PerformanceReview
    {
        return PerformanceReview::factory()->submitted()->create([
            'review_template_id' => $this->template->id,
            'review_cycle_id' => ReviewCycle::factory()->open()->create(['name' => self::CYCLE_NAME])->id,
            'employee_id' => $this->employee->id,
            ...$overrides,
        ]);
    }

    public function test_the_list_holds_only_the_own_submitted_and_acknowledged_reviews_newest_cycle_first(): void
    {
        $olderCycle = ReviewCycle::factory()->closed()->create(['start_date' => '2090-01-01']);
        $newerCycle = ReviewCycle::factory()->open()->create(['start_date' => '2090-09-01']);
        $acknowledgedReview = PerformanceReview::factory()->acknowledged()->create(['review_template_id' => $this->template->id, 'review_cycle_id' => $olderCycle->id, 'employee_id' => $this->employee->id]);
        $submittedReview = $this->createReview(['review_cycle_id' => $newerCycle->id]);
        $this->createReview(['status' => PerformanceReview::STATUS_IN_REVIEW]);
        $this->createReview(['employee_id' => Employee::factory()->create()->id]);

        $response = $this->actAsUser($this->employeeUser)->getJson(self::OWN_REVIEWS_URL)->assertOk();

        $this->assertSame(['performance_reviews'], array_keys($response->json()));
        $this->assertSame([$submittedReview->id, $acknowledgedReview->id], array_column($response->json('performance_reviews'), 'id'));
        $this->assertSame(self::REVIEW_ROW_KEYS, array_keys($response->json('performance_reviews.0')));
    }

    public function test_the_own_review_shows_scores_goals_and_observations_and_hides_the_others(): void
    {
        $review = $this->createReview();
        $criterionId = $this->listCriterionIds($this->template)[0];
        PerformanceReviewScore::factory()->create(['performance_review_id' => $review->id, 'review_template_criterion_id' => $criterionId, 'score' => 5, 'comment' => 'Excellent']);
        PerformanceReviewGoal::factory()->create(['performance_review_id' => $review->id, 'body' => 'Lead the science fair']);
        ClassroomObservation::factory()->create(['performance_review_id' => $review->id, 'observer_name' => 'Ana Reyes']);

        $response = $this->actAsUser($this->employeeUser)->getJson(self::OWN_REVIEWS_URL.'/'.$review->id)->assertOk();

        $this->assertSame([5, 'Excellent'], [$response->json('performance_review.sections.0.criteria.0.score'), $response->json('performance_review.sections.0.criteria.0.comment')]);
        $this->assertSame('Lead the science fair', $response->json('performance_review.goals.0.body'));
        $this->assertSame('Ana Reyes', $response->json('performance_review.observations.0.observer_name'));
        $this->assertTrue($response->json('performance_review.can_acknowledge'));

        $inReviewReview = $this->createReview(['status' => PerformanceReview::STATUS_IN_REVIEW]);
        $othersReview = $this->createReview(['employee_id' => Employee::factory()->create()->id]);

        $this->actAsUser($this->employeeUser)->getJson(self::OWN_REVIEWS_URL.'/'.$inReviewReview->id)->assertNotFound();
        $this->actAsUser($this->employeeUser)->getJson(self::OWN_REVIEWS_URL.'/'.$othersReview->id)->assertNotFound();
        $this->actAsUser($this->employeeUser)->putJson(self::OWN_REVIEWS_URL.'/'.$othersReview->id.'/acknowledge')->assertNotFound();
    }

    public function test_acknowledging_stores_the_comment_and_a_long_comment_answers_422(): void
    {
        $review = $this->createReview();

        $this->actAsUser($this->employeeUser)->putJson(self::OWN_REVIEWS_URL.'/'.$review->id.'/acknowledge', ['comment' => str_repeat('a', 1001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['comment']);
        $this->assertSame('submitted', $review->fresh()->status);

        $response = $this->actAsUser($this->employeeUser)->putJson(self::OWN_REVIEWS_URL.'/'.$review->id.'/acknowledge', ['comment' => 'Thank you'])->assertOk();

        $this->assertSame(['acknowledged', 'employee', 'Thank you', false], [
            $response->json('performance_review.status'),
            $response->json('performance_review.acknowledgment_method'),
            $response->json('performance_review.employee_comment'),
            $response->json('performance_review.can_acknowledge'),
        ]);
    }

    public function test_a_second_acknowledge_answers_422_and_an_in_review_review_answers_404(): void
    {
        $review = $this->createReview();
        $inReviewReview = $this->createReview(['status' => PerformanceReview::STATUS_IN_REVIEW]);

        $this->actAsUser($this->employeeUser)->putJson(self::OWN_REVIEWS_URL.'/'.$review->id.'/acknowledge')->assertOk();
        $this->actAsUser($this->employeeUser)->putJson(self::OWN_REVIEWS_URL.'/'.$review->id.'/acknowledge')
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'Only a submitted review can be acknowledged or reopened.');
        $this->actAsUser($this->employeeUser)->putJson(self::OWN_REVIEWS_URL.'/'.$inReviewReview->id.'/acknowledge')->assertNotFound();
        $this->assertSame(1, $review->events()->where('action', 'acknowledge')->count());
    }

    public function test_the_own_review_has_the_exact_keys_without_events_or_allowed_actions(): void
    {
        $review = $this->createReview();

        $response = $this->actAsUser($this->employeeUser)->getJson(self::OWN_REVIEWS_URL.'/'.$review->id)->assertOk();

        $this->assertSame(self::OWN_REVIEW_KEYS, array_keys($response->json('performance_review')));
        $this->assertArrayNotHasKey('events', $response->json('performance_review'));
        $this->assertArrayNotHasKey('allowed_actions', $response->json('performance_review'));
        $this->actAsUser(User::factory()->employee()->create())->getJson(self::OWN_REVIEWS_URL)->assertForbidden()->assertExactJson(self::NO_EMPLOYEE_BODY);
    }
}
