<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Models\ReviewTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class PerformanceReviewLifecycleTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    private ReviewTemplate $template;

    private ReviewCycle $cycle;

    private User $revieweeUser;

    private Employee $reviewee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = $this->createWeightedTemplate(['60.00', '40.00']);
        $this->cycle = ReviewCycle::factory()->open()->create(['name' => self::CYCLE_NAME]);
        $this->revieweeUser = User::factory()->employee()->create();
        $this->reviewee = Employee::factory()->linkedTo($this->revieweeUser)->create();
    }

    /** @param  array<string, mixed>  $overrides */
    private function createReview(array $overrides = []): PerformanceReview
    {
        return PerformanceReview::factory()->create(['review_template_id' => $this->template->id, 'review_cycle_id' => $this->cycle->id, 'employee_id' => $this->reviewee->id, ...$overrides]);
    }

    private function createScoredReview(): PerformanceReview
    {
        $review = $this->createReview();
        $this->scoreEveryCriterion($review, 4);

        return $review->fresh();
    }

    private function reviewUrl(PerformanceReview $review, string $suffix = ''): string
    {
        return self::PERFORMANCE_REVIEWS_URL.'/'.$review->id.$suffix;
    }

    public function test_submit_locks_the_review_records_the_event_and_notifies_the_reviewee(): void
    {
        $review = $this->createScoredReview();

        $response = $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/submit'), ['note' => 'Well done'])->assertOk();

        $this->assertSame(['submitted', '4.00', 'Very satisfactory'], [$response->json('performance_review.status'), $response->json('performance_review.overall_score'), $response->json('performance_review.rating_label')]);
        $this->assertNotNull($response->json('performance_review.submitted_at'));
        $this->assertSame(['start', 'submit'], array_column($response->json('performance_review.events'), 'action'));
        $this->assertSame(['in_review', 'submitted', 'Well done'], [$response->json('performance_review.events.1.from_status'), $response->json('performance_review.events.1.to_status'), $response->json('performance_review.events.1.note')]);
        $this->assertSame(User::where('email', 'hr@school.test')->value('id'), $review->fresh()->submitted_by_user_id);

        $notifications = $this->actAsUser($this->revieweeUser)->getJson(self::ME_URL.'/notifications')->assertOk()->json('notifications');

        $this->assertCount(1, $notifications);
        $this->assertSame(
            ['kind' => 'performance_review', 'title' => 'Review submitted', 'body' => 'Your performance review for Midyear 2091 was submitted. Open it to acknowledge.', 'subject_id' => $review->id, 'status' => 'submitted'],
            collect($notifications[0])->only(['kind', 'title', 'body', 'subject_id', 'status'])->all(),
        );
    }

    public function test_submit_needs_a_review_in_progress_with_every_criterion_scored(): void
    {
        $notStartedReview = $this->createReview();
        $partialReview = $this->createReview(['employee_id' => Employee::factory()->create()->id]);
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($partialReview, '/goals'), ['goals' => ['A goal']])->assertOk();

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($notStartedReview, '/submit'))
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'Only a review in progress can be submitted.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($partialReview, '/submit'))
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'Score every criterion before submitting the review.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($partialReview, '/submit'), ['note' => str_repeat('a', 501)])->assertUnprocessable()->assertJsonValidationErrors(['note']);

        $this->assertSame(['not_started', 'in_review'], [$notStartedReview->fresh()->status, $partialReview->fresh()->status]);
        $this->assertSame(0, $this->revieweeUser->notifications()->count());
    }

    public function test_reopen_returns_a_submitted_review_to_review_and_refuses_the_others(): void
    {
        $review = $this->createScoredReview();
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/submit'))->assertOk();

        $reopened = $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/reopen'), ['note' => 'Fix a score'])->assertOk();

        $this->assertSame('in_review', $reopened->json('performance_review.status'));
        $this->assertNull($reopened->json('performance_review.submitted_at'));
        $this->assertSame('reopen', $reopened->json('performance_review.events.2.action'));
        $this->assertSame('Fix a score', $reopened->json('performance_review.events.2.note'));

        $acknowledgedReview = $this->createReview(['employee_id' => Employee::factory()->create()->id, 'status' => PerformanceReview::STATUS_ACKNOWLEDGED, 'overall_score' => '3.00']);
        $closedReview = $this->createReview(['employee_id' => Employee::factory()->create()->id, 'review_cycle_id' => ReviewCycle::factory()->closed()->create()->id, 'status' => PerformanceReview::STATUS_SUBMITTED, 'overall_score' => '3.00']);

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($acknowledgedReview, '/reopen'))
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'Only a submitted review can be acknowledged or reopened.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($closedReview, '/reopen'))
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'The review cycle is not open.');
    }

    public function test_hr_acknowledges_on_paper_with_the_note_on_the_event(): void
    {
        $review = $this->createReview(['status' => PerformanceReview::STATUS_SUBMITTED, 'overall_score' => '3.00', 'rating_label' => 'Satisfactory']);
        $inReviewReview = $this->createReview(['employee_id' => Employee::factory()->create()->id, 'status' => PerformanceReview::STATUS_IN_REVIEW]);

        $response = $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/acknowledge'), ['note' => 'Signed copy filed'])->assertOk();

        $this->assertSame(['acknowledged', 'paper', null], [$response->json('performance_review.status'), $response->json('performance_review.acknowledgment_method'), $response->json('performance_review.employee_comment')]);
        $this->assertNotNull($response->json('performance_review.acknowledged_at'));
        $this->assertSame(['acknowledge', 'Signed copy filed'], [$response->json('performance_review.events.0.action'), $response->json('performance_review.events.0.note')]);
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($inReviewReview, '/acknowledge'))
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'Only a submitted review can be acknowledged or reopened.');
    }

    public function test_the_employee_acknowledges_with_a_comment(): void
    {
        $review = $this->createReview(['status' => PerformanceReview::STATUS_SUBMITTED, 'overall_score' => '3.00', 'rating_label' => 'Satisfactory']);

        $response = $this->actAsUser($this->revieweeUser)->putJson(self::OWN_REVIEWS_URL.'/'.$review->id.'/acknowledge', ['comment' => 'I agree with the review'])->assertOk();

        $this->assertSame(['acknowledged', 'employee', 'I agree with the review'], [$response->json('performance_review.status'), $response->json('performance_review.acknowledgment_method'), $response->json('performance_review.employee_comment')]);
        $this->assertSame($this->revieweeUser->id, $review->fresh()->acknowledged_by_user_id);
        $this->assertSame(['acknowledge'], $review->events()->pluck('action')->all());
    }

    public function test_reassigning_records_an_event_and_refuses_bad_reviewers(): void
    {
        $review = $this->createReview();
        $reviewer = Employee::factory()->create();

        $assigned = $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/reviewer'), ['reviewer_employee_id' => $reviewer->id])->assertOk();

        $this->assertSame($reviewer->id, $assigned->json('performance_review.reviewer.id'));
        $this->assertSame('reassign', $assigned->json('performance_review.events.0.action'));
        $this->assertSame($reviewer->id, $assigned->json('performance_review.events.0.reviewer.id'));
        $this->assertSame('not_started', $assigned->json('performance_review.status'));

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/reviewer'), ['reviewer_employee_id' => null])->assertOk()->assertJsonPath('performance_review.reviewer', null);
        $this->assertSame([$review->id], array_column($this->actAsPerformanceHr()->getJson(self::PERFORMANCE_REVIEWS_URL.'?needs_reviewer=1')->json('performance_reviews'), 'id'));
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/reviewer'), ['reviewer_employee_id' => $this->reviewee->id])
            ->assertUnprocessable()->assertJsonPath('errors.reviewer_employee_id.0', 'An employee cannot review themselves.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/reviewer'), ['reviewer_employee_id' => Employee::factory()->separated()->create()->id])
            ->assertUnprocessable()->assertJsonPath('errors.reviewer_employee_id.0', 'The reviewer must be an active employee.');
        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/reviewer'), [])->assertUnprocessable()->assertJsonValidationErrors(['reviewer_employee_id']);

        $submittedReview = $this->createReview(['employee_id' => Employee::factory()->create()->id, 'status' => PerformanceReview::STATUS_SUBMITTED, 'overall_score' => '3.00']);

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($submittedReview, '/reviewer'), ['reviewer_employee_id' => $reviewer->id])
            ->assertUnprocessable()->assertJsonPath('errors.performance_review.0', 'A submitted or acknowledged review cannot change.');
    }

    public function test_the_allowed_actions_follow_the_state_only(): void
    {
        $closedCycle = ReviewCycle::factory()->closed()->create();
        $scoredReview = $this->createScoredReview();
        $cases = [
            [['status' => PerformanceReview::STATUS_NOT_STARTED], ['score', 'goals', 'reassign']],
            [['status' => PerformanceReview::STATUS_IN_REVIEW], ['score', 'goals', 'reassign']],
            [['status' => PerformanceReview::STATUS_SUBMITTED, 'overall_score' => '3.00'], ['reopen', 'acknowledge']],
            [['status' => PerformanceReview::STATUS_SUBMITTED, 'overall_score' => '3.00', 'review_cycle_id' => $closedCycle->id], ['acknowledge']],
            [['status' => PerformanceReview::STATUS_ACKNOWLEDGED, 'overall_score' => '3.00'], []],
            [['status' => PerformanceReview::STATUS_NOT_STARTED, 'review_cycle_id' => $closedCycle->id], []],
        ];

        $this->assertSame(['score', 'goals', 'reassign', 'submit'], $this->actAsPerformanceHr()->getJson($this->reviewUrl($scoredReview))->json('performance_review.allowed_actions'));

        foreach ($cases as [$overrides, $expectedActions]) {
            $review = $this->createReview(['employee_id' => Employee::factory()->create()->id, ...$overrides]);

            $this->assertSame($expectedActions, $this->actAsPerformanceHr()->getJson($this->reviewUrl($review))->json('performance_review.allowed_actions'), json_encode($overrides));
        }
    }

    public function test_no_notification_is_sent_when_the_reviewee_has_no_login(): void
    {
        $review = $this->createReview(['employee_id' => Employee::factory()->create()->id]);
        $this->scoreEveryCriterion($review, 3);

        $this->actAsPerformanceHr()->putJson($this->reviewUrl($review, '/submit'))->assertOk()->assertJsonPath('performance_review.status', 'submitted');

        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_deleting_an_employee_drops_untouched_reviews_and_refuses_a_touched_one(): void
    {
        $untouchedEmployee = Employee::factory()->create();
        $untouchedReview = $this->createReview(['employee_id' => $untouchedEmployee->id]);
        $untouchedReview->events()->create(['user_id' => User::factory()->create()->id, 'action' => 'reassign', 'to_status' => 'not_started']);
        $touchedEmployee = Employee::factory()->create();
        $touchedReview = $this->createReview(['employee_id' => $touchedEmployee->id, 'status' => PerformanceReview::STATUS_IN_REVIEW]);

        $this->actAsPerformanceHr()->deleteJson(self::HR_EMPLOYEES_URL.'/'.$untouchedEmployee->id)->assertNoContent();
        $this->assertDatabaseMissing('performance_reviews', ['id' => $untouchedReview->id]);
        $this->assertDatabaseMissing('performance_review_events', ['performance_review_id' => $untouchedReview->id]);

        $this->actAsPerformanceHr()->deleteJson(self::HR_EMPLOYEES_URL.'/'.$touchedEmployee->id)
            ->assertUnprocessable()->assertExactJson(['message' => HrEmployeeController::HAS_HISTORY_MESSAGE]);
        $this->assertDatabaseHas('performance_reviews', ['id' => $touchedReview->id]);
    }
}
