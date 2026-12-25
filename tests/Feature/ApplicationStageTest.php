<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\ApplicationStageEvent;
use App\Models\JobOpening;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class ApplicationStageTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    private function applyUrl(Applicant $applicant): string
    {
        return self::APPLICANTS_URL.'/'.$applicant->id.'/applications';
    }

    private function stageUrl(Application $application): string
    {
        return self::APPLICATIONS_URL.'/'.$application->id.'/stage';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function moveTo(Application $application, array $payload): TestResponse
    {
        return $this->withToken($this->hrToken)->putJson($this->stageUrl($application), $payload);
    }

    public function test_apply_creates_the_application_and_its_first_stage_event(): void
    {
        $applicant = Applicant::factory()->create();
        $opening = JobOpening::factory()->create();

        $applyResponse = $this->withToken($this->hrToken)->postJson($this->applyUrl($applicant), ['job_opening_id' => $opening->id])->assertCreated()
            ->assertJsonPath('application.stage', 'applied')
            ->assertJsonPath('application.hired_employee', null)
            ->assertJsonPath('application.applicant.id', $applicant->id)
            ->assertJsonPath('application.job_opening.id', $opening->id)
            ->assertJsonCount(1, 'application.stage_events')
            ->assertJsonPath('application.stage_events.0.from_stage', null)
            ->assertJsonPath('application.stage_events.0.to_stage', 'applied')
            ->assertJsonPath('application.stage_events.0.actor.name', User::where('email', 'hr@school.test')->value('name'));

        $this->assertSame(self::APPLICATION_KEYS, array_keys($applyResponse->json('application')));
        $this->assertSame(self::STAGE_EVENT_KEYS, array_keys($applyResponse->json('application.stage_events.0')));
        $this->assertSame(1, ApplicationStageEvent::count());
    }

    public function test_apply_to_an_opening_that_is_not_open_is_refused(): void
    {
        $applicant = Applicant::factory()->create();

        foreach ([JobOpening::factory()->draft()->create(), JobOpening::factory()->closed()->create(), JobOpening::factory()->create(['status' => JobOpening::STATUS_ON_HOLD])] as $closedOpening) {
            $this->withToken($this->hrToken)->postJson($this->applyUrl($applicant), ['job_opening_id' => $closedOpening->id])
                ->assertUnprocessable()->assertJsonPath('errors.job_opening_id.0', Application::OPENING_NOT_OPEN_MESSAGE);
        }

        $this->withToken($this->hrToken)->postJson($this->applyUrl($applicant), ['job_opening_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('job_opening_id');
        $this->assertSame(0, Application::count());
    }

    public function test_applying_twice_to_the_same_opening_is_refused(): void
    {
        $application = Application::factory()->create();

        $this->withToken($this->hrToken)->postJson($this->applyUrl($application->applicant), ['job_opening_id' => $application->job_opening_id])
            ->assertUnprocessable()->assertJsonPath('errors.job_opening_id.0', Application::DUPLICATE_MESSAGE);

        $otherOpening = JobOpening::factory()->create();
        $this->withToken($this->hrToken)->postJson($this->applyUrl($application->applicant), ['job_opening_id' => $otherOpening->id])->assertCreated();
        $this->assertSame(2, Application::count());
    }

    public function test_a_purged_applicant_cannot_apply(): void
    {
        $purgedApplicant = Applicant::factory()->purged()->create();
        $opening = JobOpening::factory()->create();

        $this->withToken($this->hrToken)->postJson($this->applyUrl($purgedApplicant), ['job_opening_id' => $opening->id])
            ->assertUnprocessable()->assertJsonPath('errors.applicant.0', Applicant::PURGED_MESSAGE);

        $this->assertSame(0, Application::count());
    }

    public function test_a_forward_move_may_skip_stages_and_records_the_actor_the_note_and_the_date(): void
    {
        $application = Application::factory()->create();
        $this->travelTo('2090-07-01 10:00:00');

        $moveResponse = $this->moveTo($application, ['stage' => 'offer', 'note' => 'Strong demo at the school fair'])->assertOk()
            ->assertJsonPath('application.stage', 'offer')
            ->assertJsonCount(1, 'application.stage_events')
            ->assertJsonPath('application.stage_events.0.from_stage', 'applied')
            ->assertJsonPath('application.stage_events.0.to_stage', 'offer')
            ->assertJsonPath('application.stage_events.0.note', 'Strong demo at the school fair');

        $this->assertStringStartsWith('2090-07-01', $moveResponse->json('application.stage_events.0.created_at'));
        $this->assertSame(1, ApplicationStageEvent::where('application_id', $application->id)->whereNotNull('user_id')->count());
    }

    public function test_a_backward_or_same_stage_move_is_refused_and_writes_no_event(): void
    {
        $application = Application::factory()->atStage('interview')->create();

        foreach (['screening', 'interview'] as $refusedStage) {
            $this->moveTo($application, ['stage' => $refusedStage])->assertUnprocessable()
                ->assertJsonPath('errors.stage.0', sprintf(Application::INVALID_TRANSITION_MESSAGE, 'interview', $refusedStage));
        }

        $this->assertSame(0, ApplicationStageEvent::count());
        $this->assertSame('interview', $application->fresh()->stage);
    }

    public function test_demo_teaching_needs_the_opening_flag(): void
    {
        $plainApplication = Application::factory()->create();
        $demoApplication = Application::factory()->create(['job_opening_id' => JobOpening::factory()->withDemoTeaching()->create()->id]);

        $this->moveTo($plainApplication, ['stage' => 'demo_teaching'])->assertUnprocessable()->assertJsonValidationErrors('stage');
        $this->moveTo($demoApplication, ['stage' => 'demo_teaching'])->assertOk()->assertJsonPath('application.stage', 'demo_teaching');
    }

    public function test_reject_and_withdraw_work_from_every_open_stage(): void
    {
        foreach (Application::PIPELINE_STAGES as $openStage) {
            foreach (['rejected', 'withdrawn'] as $closingStage) {
                $application = Application::factory()->atStage($openStage)->create(['job_opening_id' => JobOpening::factory()->withDemoTeaching()->create()->id]);

                $this->moveTo($application, ['stage' => $closingStage])->assertOk()->assertJsonPath('application.stage', $closingStage)->assertJsonPath('application.allowed_stages', []);
            }
        }
    }

    public function test_a_hired_rejected_or_withdrawn_application_refuses_every_move(): void
    {
        foreach (Application::TERMINAL_STAGES as $terminalStage) {
            $application = Application::factory()->atStage($terminalStage)->create();

            foreach (Application::MOVE_STAGES as $targetStage) {
                $this->moveTo($application, ['stage' => $targetStage])->assertUnprocessable()->assertJsonValidationErrors('stage');
            }

            $this->assertSame($terminalStage, $application->fresh()->stage);
        }

        $this->assertSame(0, ApplicationStageEvent::count());
    }

    public function test_hired_and_applied_are_not_valid_move_targets(): void
    {
        $application = Application::factory()->create();

        foreach (['hired', 'applied', 'bogus'] as $badStage) {
            $this->moveTo($application, ['stage' => $badStage])->assertUnprocessable()->assertJsonValidationErrors('stage');
        }

        $this->moveTo($application, [])->assertUnprocessable()->assertJsonValidationErrors('stage');
        $this->moveTo($application, ['stage' => 'screening', 'note' => str_repeat('a', 501)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->assertSame('applied', $application->fresh()->stage);
    }

    public function test_allowed_stages_follow_the_transition_map(): void
    {
        $plainApplication = Application::factory()->create();
        $demoApplication = Application::factory()->create(['job_opening_id' => JobOpening::factory()->withDemoTeaching()->create()->id]);
        $offerApplication = Application::factory()->atStage('offer')->create();
        $hiredApplication = Application::factory()->atStage('hired')->create();

        $allowed = fn (Application $application) => $this->withToken($this->hrToken)->getJson($this->applyUrl($application->applicant))->json('applications.0.allowed_stages');

        $this->assertSame(['screening', 'interview', 'offer', 'rejected', 'withdrawn'], $allowed($plainApplication));
        $this->assertSame(['screening', 'interview', 'demo_teaching', 'offer', 'rejected', 'withdrawn'], $allowed($demoApplication));
        $this->assertSame(['rejected', 'withdrawn'], $allowed($offerApplication));
        $this->assertSame([], $allowed($hiredApplication));
    }

    public function test_the_board_lists_every_row_by_id_and_filters_by_stage(): void
    {
        $opening = JobOpening::factory()->create();
        $first = Application::factory()->create(['job_opening_id' => $opening->id]);
        $second = Application::factory()->atStage('screening')->create(['job_opening_id' => $opening->id]);
        Application::factory()->create();

        $boardResponse = $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'/'.$opening->id.'/applications')->assertOk()->assertJsonCount(2, 'applications');

        $this->assertSame([$first->id, $second->id], array_column($boardResponse->json('applications'), 'id'));
        $this->assertSame(self::BOARD_ROW_KEYS, array_keys($boardResponse->json('applications.0')));
        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'/'.$opening->id.'/applications?stage=screening')->assertOk()->assertJsonCount(1, 'applications')->assertJsonPath('applications.0.id', $second->id);
        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'/'.$opening->id.'/applications?stage=bogus')->assertUnprocessable()->assertJsonValidationErrors('stage');
    }

    public function test_the_board_query_count_does_not_grow_with_the_rows(): void
    {
        $opening = JobOpening::factory()->create();
        Application::factory()->count(2)->create(['job_opening_id' => $opening->id]);
        $boardUrl = self::JOB_OPENINGS_URL.'/'.$opening->id.'/applications';
        $this->withToken($this->hrToken)->getJson($boardUrl)->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($this->hrToken)->getJson($boardUrl)->assertOk()->assertJsonCount(2, 'applications');
        $smallBoardQueries = $this->countQueriesWithoutTokens();

        Application::factory()->count(18)->create(['job_opening_id' => $opening->id]);
        DB::flushQueryLog();
        $this->withToken($this->hrToken)->getJson($boardUrl)->assertOk()->assertJsonCount(20, 'applications');

        $this->assertSame($smallBoardQueries, $this->countQueriesWithoutTokens());
    }

    public function test_the_applicant_applications_list_is_newest_first_with_the_history_oldest_first(): void
    {
        $applicant = Applicant::factory()->create();
        $olderApplication = Application::factory()->create(['applicant_id' => $applicant->id]);
        $newerApplication = Application::factory()->create(['applicant_id' => $applicant->id]);
        $this->moveTo($newerApplication, ['stage' => 'screening'])->assertOk();
        $this->moveTo($newerApplication, ['stage' => 'offer'])->assertOk();

        $listResponse = $this->withToken($this->hrToken)->getJson($this->applyUrl($applicant))->assertOk()->assertJsonCount(2, 'applications');

        $this->assertSame([$newerApplication->id, $olderApplication->id], array_column($listResponse->json('applications'), 'id'));
        $this->assertSame(['screening', 'offer'], array_column($listResponse->json('applications.0.stage_events'), 'to_stage'));
    }

    public function test_unknown_ids_answer_404_after_validation(): void
    {
        $opening = JobOpening::factory()->create();

        $this->withToken($this->hrToken)->putJson(self::APPLICATIONS_URL.'/999999/stage', ['stage' => 'bogus'])->assertUnprocessable();
        $this->withToken($this->hrToken)->putJson(self::APPLICATIONS_URL.'/999999/stage', ['stage' => 'screening'])->assertNotFound();
        $this->withToken($this->hrToken)->postJson(self::APPLICANTS_URL.'/999999/applications', ['job_opening_id' => $opening->id])->assertNotFound();
        $this->withToken($this->hrToken)->postJson(self::APPLICANTS_URL.'/999999/applications', [])->assertUnprocessable();
        $this->withToken($this->hrToken)->getJson(self::APPLICANTS_URL.'/999999/applications')->assertNotFound();
        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'/999999/applications')->assertNotFound();
    }
}
