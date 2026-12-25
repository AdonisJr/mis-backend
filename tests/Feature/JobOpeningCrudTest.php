<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Department;
use App\Models\JobOpening;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class JobOpeningCrudTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    private function openingUrl(JobOpening $opening, string $suffix = ''): string
    {
        return self::JOB_OPENINGS_URL.'/'.$opening->id.$suffix;
    }

    public function test_list_is_paginated_newest_first_with_exact_keys_and_filters(): void
    {
        $department = Department::factory()->create();
        JobOpening::factory()->count(15)->create();
        $closedOpening = JobOpening::factory()->closed()->create(['department_id' => $department->id]);
        Application::factory()->create(['job_opening_id' => $closedOpening->id]);

        $firstPage = $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL)->assertOk()
            ->assertJsonCount(15, 'job_openings')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'per_page' => 15, 'total' => 16])
            ->assertJsonPath('job_openings.0.id', $closedOpening->id)
            ->assertJsonPath('job_openings.0.application_count', 1);
        $this->assertSame(self::OPENING_KEYS, array_keys($firstPage->json('job_openings.0')));

        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'?status=closed')->assertOk()->assertJsonCount(1, 'job_openings');
        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'?department_id='.$department->id)->assertOk()->assertJsonCount(1, 'job_openings');
        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'?position_id='.$closedOpening->position_id)->assertOk()->assertJsonCount(1, 'job_openings');
        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_create_returns_201_as_a_draft_with_the_exact_keys(): void
    {
        $position = Position::factory()->create(['title' => 'Science Teacher']);

        $createResponse = $this->withToken($this->hrToken)->postJson(self::JOB_OPENINGS_URL, $this->buildOpeningPayload(['position_id' => $position->id]))
            ->assertCreated()
            ->assertJsonPath('job_opening.status', JobOpening::STATUS_DRAFT)
            ->assertJsonPath('job_opening.position', ['id' => $position->id, 'title' => 'Science Teacher'])
            ->assertJsonPath('job_opening.opened_on', null)
            ->assertJsonPath('job_opening.application_count', 0)
            ->assertJsonPath('job_opening.requires_demo_teaching', false);

        $this->assertSame(self::OPENING_KEYS, array_keys($createResponse->json('job_opening')));
        $this->assertDatabaseHas('job_openings', ['id' => $createResponse->json('job_opening.id'), 'status' => JobOpening::STATUS_DRAFT]);
    }

    public function test_validation_rejects_a_missing_or_inactive_position_bad_slots_and_a_bad_type(): void
    {
        $inactivePosition = Position::factory()->inactive()->create();

        $this->withToken($this->hrToken)->postJson(self::JOB_OPENINGS_URL, $this->buildOpeningPayload(['position_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('position_id');
        $this->withToken($this->hrToken)->postJson(self::JOB_OPENINGS_URL, $this->buildOpeningPayload(['position_id' => $inactivePosition->id]))->assertUnprocessable()->assertJsonValidationErrors('position_id');

        foreach ([['slots' => 0], ['slots' => 1000], ['employment_type' => 'volunteer']] as $badOverride) {
            $this->withToken($this->hrToken)->postJson(self::JOB_OPENINGS_URL, $this->buildOpeningPayload($badOverride))->assertUnprocessable()->assertJsonValidationErrors(array_key_first($badOverride));
        }

        $this->withToken($this->hrToken)->postJson(self::JOB_OPENINGS_URL, $this->buildOpeningPayload(['slots' => 999]))->assertCreated();
        $this->assertSame(1, JobOpening::count());
    }

    public function test_update_keeps_a_position_the_opening_already_holds_but_not_another_inactive_one(): void
    {
        $heldPosition = Position::factory()->create();
        $opening = JobOpening::factory()->create(['position_id' => $heldPosition->id]);
        $heldPosition->forceFill(['is_active' => false])->save();
        $otherInactive = Position::factory()->inactive()->create();

        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening), $this->buildOpeningPayload(['position_id' => $heldPosition->id, 'slots' => 5]))
            ->assertOk()->assertJsonPath('job_opening.slots', 5)->assertJsonPath('job_opening.status', JobOpening::STATUS_OPEN);
        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening), $this->buildOpeningPayload(['position_id' => $otherInactive->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('position_id');
        $this->withToken($this->hrToken)->getJson($this->openingUrl($opening))->assertOk()->assertJsonPath('job_opening.slots', 5);
    }

    public function test_opening_stamps_the_first_open_date_once(): void
    {
        $opening = JobOpening::factory()->draft()->create();
        $this->travelTo('2090-05-04 09:00:00');

        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), ['status' => 'open'])
            ->assertOk()->assertJsonPath('job_opening.status', 'open')->assertJsonPath('job_opening.opened_on', '2090-05-04')->assertJsonPath('job_opening.closed_on', null);

        $this->travelTo('2090-05-20 09:00:00');
        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), ['status' => 'on_hold'])->assertOk()->assertJsonPath('job_opening.opened_on', '2090-05-04');
        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), ['status' => 'open'])->assertOk()->assertJsonPath('job_opening.opened_on', '2090-05-04');
    }

    public function test_closing_stamps_the_close_date_and_reopening_clears_it(): void
    {
        $opening = JobOpening::factory()->create();
        $this->travelTo('2090-06-10 09:00:00');

        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), ['status' => 'closed'])
            ->assertOk()->assertJsonPath('job_opening.closed_on', '2090-06-10');
        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), ['status' => 'open'])
            ->assertOk()->assertJsonPath('job_opening.closed_on', null)->assertJsonPath('job_opening.opened_on', '2090-01-02');
    }

    public function test_the_same_status_and_the_draft_target_are_refused(): void
    {
        $opening = JobOpening::factory()->create();

        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), ['status' => 'open'])
            ->assertUnprocessable()->assertJsonPath('errors.status.0', JobOpening::SAME_STATUS_MESSAGE);
        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), ['status' => 'draft'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->withToken($this->hrToken)->putJson($this->openingUrl($opening, '/status'), [])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_delete_returns_204_without_applications(): void
    {
        $opening = JobOpening::factory()->create();

        $this->withToken($this->hrToken)->deleteJson($this->openingUrl($opening))->assertNoContent();
        $this->assertDatabaseMissing('job_openings', ['id' => $opening->id]);
    }

    public function test_delete_with_applications_is_refused(): void
    {
        $opening = JobOpening::factory()->create();
        Application::factory()->create(['job_opening_id' => $opening->id]);

        $this->withToken($this->hrToken)->deleteJson($this->openingUrl($opening))
            ->assertUnprocessable()->assertJsonPath('errors.job_opening.0', JobOpening::HAS_APPLICATIONS_MESSAGE);
        $this->assertDatabaseHas('job_openings', ['id' => $opening->id]);
    }

    public function test_an_unknown_opening_answers_422_for_bad_input_before_404(): void
    {
        $this->withToken($this->hrToken)->putJson(self::JOB_OPENINGS_URL.'/999999', $this->buildOpeningPayload(['slots' => 0]))->assertUnprocessable();
        $this->withToken($this->hrToken)->putJson(self::JOB_OPENINGS_URL.'/999999', $this->buildOpeningPayload())->assertNotFound();
        $this->withToken($this->hrToken)->putJson(self::JOB_OPENINGS_URL.'/999999/status', ['status' => 'open'])->assertNotFound();
        $this->withToken($this->hrToken)->getJson(self::JOB_OPENINGS_URL.'/999999')->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson(self::JOB_OPENINGS_URL.'/999999')->assertNotFound();
    }

    public function test_deleting_a_position_used_only_by_an_opening_nulls_the_link(): void
    {
        $position = Position::factory()->create();
        $opening = JobOpening::factory()->create(['position_id' => $position->id]);

        $this->withToken($this->hrToken)->deleteJson(self::POSITIONS_URL.'/'.$position->id)->assertNoContent();

        $this->withToken($this->hrToken)->getJson($this->openingUrl($opening))->assertOk()->assertJsonPath('job_opening.position', null);
    }
}
