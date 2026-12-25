<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Interview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class InterviewCrudTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private string $hrToken;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
        $this->application = Application::factory()->atStage('interview')->create();
    }

    private function interviewsUrl(?Application $application = null): string
    {
        return self::APPLICATIONS_URL.'/'.($application ?? $this->application)->id.'/interviews';
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildInterviewPayload(array $overrides = []): array
    {
        return [
            'scheduled_at' => '2090-03-10 09:30',
            'interviewers' => 'Principal and head teacher',
            'notes' => 'Calm and prepared',
            'rating' => 4,
            'recommendation' => 'Proceed to offer',
            ...$overrides,
        ];
    }

    public function test_the_list_is_ordered_by_schedule_then_id(): void
    {
        $later = Interview::factory()->create(['application_id' => $this->application->id, 'scheduled_at' => '2090-03-12 09:00:00']);
        $earlier = Interview::factory()->create(['application_id' => $this->application->id, 'scheduled_at' => '2090-03-11 09:00:00']);
        $sameTime = Interview::factory()->create(['application_id' => $this->application->id, 'scheduled_at' => '2090-03-11 09:00:00']);
        Interview::factory()->create();

        $listResponse = $this->withToken($this->hrToken)->getJson($this->interviewsUrl())->assertOk()->assertJsonCount(3, 'interviews');

        $this->assertSame([$earlier->id, $sameTime->id, $later->id], array_column($listResponse->json('interviews'), 'id'));
    }

    public function test_create_returns_201_with_the_exact_keys_and_the_schedule_format(): void
    {
        $createResponse = $this->withToken($this->hrToken)->postJson($this->interviewsUrl(), $this->buildInterviewPayload())->assertCreated()
            ->assertJsonPath('interview.application_id', $this->application->id)
            ->assertJsonPath('interview.scheduled_at', '2090-03-10 09:30')
            ->assertJsonPath('interview.rating', 4);

        $this->assertSame(self::INTERVIEW_KEYS, array_keys($createResponse->json('interview')));
        $this->withToken($this->hrToken)->postJson($this->interviewsUrl(), $this->buildInterviewPayload(['notes' => null, 'rating' => null, 'recommendation' => null]))->assertCreated()->assertJsonPath('interview.notes', null);
    }

    public function test_field_validation_covers_the_rating_range_and_the_text_limits(): void
    {
        $badPayloads = [
            'scheduled_at' => ['scheduled_at' => '2090-03-10'],
            'interviewers' => ['interviewers' => null],
            'rating' => ['rating' => 0],
            'notes' => ['notes' => str_repeat('a', 5001)],
            'recommendation' => ['recommendation' => str_repeat('a', 1001)],
        ];

        foreach ($badPayloads as $field => $override) {
            $this->withToken($this->hrToken)->postJson($this->interviewsUrl(), $this->buildInterviewPayload($override))->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->withToken($this->hrToken)->postJson($this->interviewsUrl(), $this->buildInterviewPayload(['rating' => 6]))->assertUnprocessable()->assertJsonValidationErrors('rating');
        $this->withToken($this->hrToken)->postJson($this->interviewsUrl(), $this->buildInterviewPayload(['rating' => 5, 'notes' => str_repeat('a', 5000)]))->assertCreated();
        $this->assertSame(1, Interview::count());
    }

    public function test_update_changes_the_interview(): void
    {
        $interview = Interview::factory()->create(['application_id' => $this->application->id]);

        $this->withToken($this->hrToken)->putJson(self::INTERVIEWS_URL.'/'.$interview->id, $this->buildInterviewPayload(['rating' => 2, 'notes' => 'Late arrival']))->assertOk()
            ->assertJsonPath('interview.rating', 2)->assertJsonPath('interview.notes', 'Late arrival');

        $this->assertSame('Late arrival', $interview->fresh()->notes);
    }

    public function test_delete_returns_204(): void
    {
        $interview = Interview::factory()->create(['application_id' => $this->application->id]);

        $this->withToken($this->hrToken)->deleteJson(self::INTERVIEWS_URL.'/'.$interview->id)->assertNoContent();

        $this->assertDatabaseMissing('interviews', ['id' => $interview->id]);
    }

    public function test_writes_on_a_hired_rejected_or_withdrawn_application_are_refused(): void
    {
        foreach (Application::TERMINAL_STAGES as $terminalStage) {
            $closedApplication = Application::factory()->atStage($terminalStage)->create();
            $interview = Interview::factory()->create(['application_id' => $closedApplication->id]);

            $this->withToken($this->hrToken)->postJson($this->interviewsUrl($closedApplication), $this->buildInterviewPayload())->assertUnprocessable()->assertJsonPath('errors.application.0', Application::CLOSED_MESSAGE);
            $this->withToken($this->hrToken)->putJson(self::INTERVIEWS_URL.'/'.$interview->id, $this->buildInterviewPayload())->assertUnprocessable()->assertJsonPath('errors.application.0', Application::CLOSED_MESSAGE);
            $this->withToken($this->hrToken)->deleteJson(self::INTERVIEWS_URL.'/'.$interview->id)->assertUnprocessable()->assertJsonPath('errors.application.0', Application::CLOSED_MESSAGE);
            $this->withToken($this->hrToken)->getJson($this->interviewsUrl($closedApplication))->assertOk()->assertJsonCount(1, 'interviews');
        }
    }

    public function test_unknown_ids_answer_404_after_validation(): void
    {
        $this->withToken($this->hrToken)->postJson(self::APPLICATIONS_URL.'/999999/interviews', [])->assertUnprocessable();
        $this->withToken($this->hrToken)->postJson(self::APPLICATIONS_URL.'/999999/interviews', $this->buildInterviewPayload())->assertNotFound();
        $this->withToken($this->hrToken)->getJson(self::APPLICATIONS_URL.'/999999/interviews')->assertNotFound();
        $this->withToken($this->hrToken)->putJson(self::INTERVIEWS_URL.'/999999', [])->assertUnprocessable();
        $this->withToken($this->hrToken)->putJson(self::INTERVIEWS_URL.'/999999', $this->buildInterviewPayload())->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson(self::INTERVIEWS_URL.'/999999')->assertNotFound();
    }
}
