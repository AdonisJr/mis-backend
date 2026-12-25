<?php

namespace Tests\Feature;

use App\Http\Controllers\SchoolYearController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\Position;
use App\Models\ReviewCycle;
use App\Models\ReviewCycleTemplate;
use App\Models\ReviewTemplate;
use App\Models\SchoolYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class ReviewCycleTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    private ReviewTemplate $template;

    private Position $position;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = $this->createWeightedTemplate(['100.00']);
        $this->position = Position::factory()->create();
    }

    private function createDraftCycleMapping(?ReviewTemplate $template = null, ?Position $position = null, ?string $employmentType = null): ReviewCycle
    {
        $cycle = ReviewCycle::factory()->create();
        ReviewCycleTemplate::factory()->create([
            'review_cycle_id' => $cycle->id,
            'review_template_id' => ($template ?? $this->template)->id,
            'position_id' => ($position ?? $this->position)->id,
            'employment_type' => $employmentType,
        ]);

        return $cycle;
    }

    private function openUrl(ReviewCycle $cycle): string
    {
        return self::REVIEW_CYCLES_URL.'/'.$cycle->id.'/open';
    }

    public function test_creating_a_cycle_answers_201_as_a_draft_with_the_exact_keys(): void
    {
        $response = $this->actAsPerformanceHr()->postJson(self::REVIEW_CYCLES_URL, $this->buildCyclePayload($this->template, $this->position))->assertCreated();
        $cycle = $response->json('review_cycle');

        $this->assertSame(self::REVIEW_CYCLE_KEYS, array_keys($cycle));
        $this->assertSame(['id', 'name'], array_keys($cycle['school_year']));
        $this->assertSame(self::REVIEW_ASSIGNMENT_KEYS, array_keys($cycle['assignments'][0]));
        $this->assertSame('draft', $cycle['status']);
        $this->assertSame(['2091-01-05', '2091-01-31'], [$cycle['start_date'], $cycle['due_date']]);
        $this->assertSame([null, null, 0, 0], [$cycle['opened_at'], $cycle['closed_at'], $cycle['review_count'], $cycle['submitted_count']]);
        $this->assertSame($this->template->id, $cycle['assignments'][0]['review_template']['id']);
        $this->assertSame($this->position->title, $cycle['assignments'][0]['position']['title']);
    }

    public function test_the_due_date_may_equal_the_start_date_but_not_precede_it(): void
    {
        $this->actAsPerformanceHr()->postJson(self::REVIEW_CYCLES_URL, $this->buildCyclePayload($this->template, $this->position, ['due_date' => '2091-01-05']))->assertCreated();
        $this->actAsPerformanceHr()->postJson(self::REVIEW_CYCLES_URL, $this->buildCyclePayload($this->template, $this->position, ['due_date' => '2091-01-04']))
            ->assertUnprocessable()->assertJsonValidationErrors(['due_date']);
    }

    public function test_assignments_are_validated(): void
    {
        $inactiveTemplate = ReviewTemplate::factory()->inactive()->withWeights(['100.00'])->create();
        $duplicate = ['review_template_id' => $this->template->id, 'position_id' => $this->position->id, 'employment_type' => 'regular'];

        $this->actAsPerformanceHr()->postJson(self::REVIEW_CYCLES_URL, $this->buildCyclePayload($inactiveTemplate, $this->position))
            ->assertUnprocessable()->assertJsonValidationErrors(['assignments.0.review_template_id' => 'The template is inactive.']);
        $this->actAsPerformanceHr()->postJson(self::REVIEW_CYCLES_URL, $this->buildCyclePayload($this->template, $this->position, ['assignments' => [$duplicate, $duplicate]]))
            ->assertUnprocessable()->assertJsonPath('errors.assignments.0', self::REVIEW_CYCLE_ASSIGNMENT_ERROR);
        $this->actAsPerformanceHr()->postJson(self::REVIEW_CYCLES_URL, $this->buildCyclePayload($this->template, $this->position, ['assignments' => [[...$duplicate, 'employment_type' => 'seasonal']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['assignments.0.employment_type']);
        $this->assertSame(0, ReviewCycle::count());
    }

    public function test_a_draft_cycle_updates_and_a_non_draft_cycle_answers_422(): void
    {
        $draftCycle = $this->createDraftCycleMapping();
        $otherPosition = Position::factory()->create();

        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/'.$draftCycle->id, $this->buildCyclePayload($this->template, $otherPosition, ['name' => 'Renamed cycle']))
            ->assertOk()
            ->assertJsonPath('review_cycle.name', 'Renamed cycle')
            ->assertJsonPath('review_cycle.assignments.0.position.id', $otherPosition->id);
        $this->assertSame(1, $draftCycle->assignments()->count());

        $openCycle = ReviewCycle::factory()->open()->create();

        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/'.$openCycle->id, $this->buildCyclePayload($this->template, $this->position))
            ->assertUnprocessable()->assertJsonPath('errors.review_cycle.0', 'Only a draft review cycle can change.');
        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/999999', $this->buildCyclePayload($this->template, $this->position))->assertNotFound();
    }

    public function test_a_draft_cycle_deletes_with_204_and_an_open_cycle_answers_422(): void
    {
        $draftCycle = $this->createDraftCycleMapping();
        $openCycle = ReviewCycle::factory()->open()->create();

        $this->actAsPerformanceHr()->deleteJson(self::REVIEW_CYCLES_URL.'/'.$draftCycle->id)->assertNoContent();
        $this->assertDatabaseMissing('review_cycles', ['id' => $draftCycle->id]);
        $this->assertDatabaseMissing('review_cycle_templates', ['review_cycle_id' => $draftCycle->id]);
        $this->actAsPerformanceHr()->deleteJson(self::REVIEW_CYCLES_URL.'/'.$openCycle->id)
            ->assertUnprocessable()->assertJsonPath('errors.review_cycle.0', 'Only a draft review cycle can change.');
    }

    public function test_the_list_is_paginated_newest_start_first_and_filterable(): void
    {
        $schoolYear = SchoolYear::factory()->create();
        ReviewCycle::factory()->count(15)->create(['school_year_id' => $schoolYear->id, 'start_date' => '2090-01-01']);
        $newestCycle = ReviewCycle::factory()->open()->create(['school_year_id' => $schoolYear->id, 'start_date' => '2090-09-01']);
        $otherYearCycle = ReviewCycle::factory()->closed()->create(['start_date' => '2090-05-01']);

        $firstPage = $this->actAsPerformanceHr()->getJson(self::REVIEW_CYCLES_URL)->assertOk();

        $this->assertCount(15, $firstPage->json('review_cycles'));
        $this->assertSame($newestCycle->id, $firstPage->json('review_cycles.0.id'));
        $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 15, 'total' => 17], $firstPage->json('meta'));
        $this->assertSame(self::REVIEW_CYCLE_KEYS, array_keys($firstPage->json('review_cycles.0')));
        $this->actAsPerformanceHr()->getJson(self::REVIEW_CYCLES_URL.'?status=closed')->assertJsonPath('meta.total', 1)->assertJsonPath('review_cycles.0.id', $otherYearCycle->id);
        $this->actAsPerformanceHr()->getJson(self::REVIEW_CYCLES_URL.'?school_year_id='.$schoolYear->id)->assertJsonPath('meta.total', 16);
        $this->actAsPerformanceHr()->getJson(self::REVIEW_CYCLES_URL.'?status=paused')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_opening_generates_one_review_per_active_or_on_leave_employee(): void
    {
        $cycle = $this->createDraftCycleMapping();
        $activeEmployee = Employee::factory()->create(['position_id' => $this->position->id]);
        $onLeaveEmployee = Employee::factory()->onLeave()->create(['position_id' => $this->position->id]);
        $separatedEmployee = Employee::factory()->separated()->create(['position_id' => $this->position->id]);

        $response = $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))->assertOk();

        $this->assertSame(['review_cycle', 'generated_count'], array_keys($response->json()));
        $this->assertSame(2, $response->json('generated_count'));
        $this->assertSame(['open', 2, 0], [$response->json('review_cycle.status'), $response->json('review_cycle.review_count'), $response->json('review_cycle.submitted_count')]);
        $this->assertNotNull($response->json('review_cycle.opened_at'));
        $this->assertEqualsCanonicalizing(
            [$activeEmployee->id, $onLeaveEmployee->id],
            PerformanceReview::where('review_cycle_id', $cycle->id)->pluck('employee_id')->all(),
        );
        $this->assertFalse(PerformanceReview::where('employee_id', $separatedEmployee->id)->exists());
        $this->assertSame(['not_started'], PerformanceReview::pluck('status')->unique()->values()->all());
    }

    public function test_the_exact_employment_type_row_beats_the_position_only_row(): void
    {
        $regularTemplate = $this->createWeightedTemplate(['100.00']);
        $cycle = $this->createDraftCycleMapping();
        ReviewCycleTemplate::factory()->create(['review_cycle_id' => $cycle->id, 'review_template_id' => $regularTemplate->id, 'position_id' => $this->position->id, 'employment_type' => 'regular']);
        $regularEmployee = Employee::factory()->create(['position_id' => $this->position->id, 'employment_type' => 'regular']);
        $partTimeEmployee = Employee::factory()->create(['position_id' => $this->position->id, 'employment_type' => 'part_time']);

        $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))->assertOk()->assertJsonPath('generated_count', 2);

        $this->assertSame($regularTemplate->id, PerformanceReview::where('employee_id', $regularEmployee->id)->value('review_template_id'));
        $this->assertSame($this->template->id, PerformanceReview::where('employee_id', $partTimeEmployee->id)->value('review_template_id'));
    }

    public function test_opening_with_unmapped_employees_answers_422_naming_up_to_five_and_generates_nothing(): void
    {
        $cycle = $this->createDraftCycleMapping();
        Employee::factory()->create(['position_id' => $this->position->id]);
        $unmappedEmployees = [];

        foreach (['Aaron', 'Bravo', 'Cole', 'Dumo', 'Egan', 'Fajardo', 'Garcia'] as $lastName) {
            $unmappedEmployees[] = Employee::factory()->create(['last_name' => $lastName, 'first_name' => 'Ana', 'position_id' => null]);
        }

        $namedEmployees = collect(array_slice($unmappedEmployees, 0, 5))->map(fn (Employee $employee) => $employee->employee_no.' '.$employee->last_name.', Ana')->implode('; ');

        $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))
            ->assertUnprocessable()
            ->assertJsonPath('errors.review_cycle.0', 'Map a template for every active employee before opening the cycle. 7 employee(s) have no position or no mapped template: '.$namedEmployees.'; and 2 more.');

        $this->assertSame(0, PerformanceReview::count());
        $this->assertSame('draft', $cycle->fresh()->status);
    }

    public function test_an_inactive_mapped_template_blocks_opening_while_an_unchanged_draft_still_saves(): void
    {
        $cycle = $this->createDraftCycleMapping();
        Employee::factory()->create(['position_id' => $this->position->id]);
        $this->template->forceFill(['is_active' => false])->save();

        $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))
            ->assertUnprocessable()
            ->assertJsonPath('errors.review_cycle.0', 'Reactivate or replace the inactive template "'.$this->template->name.'" before opening the cycle.');
        $this->assertSame(0, PerformanceReview::count());
        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/'.$cycle->id, $this->buildCyclePayload($this->template, $this->position))->assertOk();
    }

    public function test_the_default_reviewer_is_the_department_head_or_null(): void
    {
        $cycle = $this->createDraftCycleMapping();
        $head = Employee::factory()->create(['position_id' => $this->position->id]);
        $headedDepartment = Department::factory()->create(['head_employee_id' => $head->id]);
        $head->forceFill(['department_id' => $headedDepartment->id])->save();
        $member = Employee::factory()->create(['position_id' => $this->position->id, 'department_id' => $headedDepartment->id]);
        $separatedHead = Employee::factory()->separated()->create();
        $leaderlessMember = Employee::factory()->create(['position_id' => $this->position->id, 'department_id' => Department::factory()->create(['head_employee_id' => $separatedHead->id])->id]);
        $departmentless = Employee::factory()->create(['position_id' => $this->position->id]);

        $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))->assertOk()->assertJsonPath('generated_count', 4);

        $reviewerIds = PerformanceReview::pluck('reviewer_employee_id', 'employee_id');
        $this->assertSame($head->id, $reviewerIds[$member->id]);
        $this->assertNull($reviewerIds[$head->id]);
        $this->assertNull($reviewerIds[$leaderlessMember->id]);
        $this->assertNull($reviewerIds[$departmentless->id]);
    }

    public function test_a_second_open_answers_422_and_generates_nothing_more(): void
    {
        $cycle = $this->createDraftCycleMapping();
        Employee::factory()->create(['position_id' => $this->position->id]);

        $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))->assertOk();
        Employee::factory()->create(['position_id' => $this->position->id]);
        $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))
            ->assertUnprocessable()->assertJsonPath('errors.review_cycle.0', 'Only a draft review cycle can change.');

        $this->assertSame(1, PerformanceReview::count());
        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/999999/open')->assertNotFound();
    }

    public function test_a_cycle_closes_from_open_only_and_the_show_lists_progress_per_department(): void
    {
        $cycle = $this->createDraftCycleMapping();
        $alphaDepartment = Department::factory()->create(['name' => 'Alpha unit']);
        $betaDepartment = Department::factory()->create(['name' => 'Beta unit']);
        $alphaEmployee = Employee::factory()->create(['position_id' => $this->position->id, 'department_id' => $alphaDepartment->id]);
        Employee::factory()->create(['position_id' => $this->position->id, 'department_id' => $betaDepartment->id]);
        Employee::factory()->create(['position_id' => $this->position->id]);

        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/'.$cycle->id.'/close')
            ->assertUnprocessable()->assertJsonPath('errors.review_cycle.0', 'Only an open review cycle can be closed.');
        $this->actAsPerformanceHr()->putJson($this->openUrl($cycle))->assertOk();
        PerformanceReview::where('employee_id', $alphaEmployee->id)->update(['status' => 'submitted']);

        $show = $this->actAsPerformanceHr()->getJson(self::REVIEW_CYCLES_URL.'/'.$cycle->id)->assertOk();

        $this->assertSame(['review_cycle', 'progress'], array_keys($show->json()));
        $this->assertSame(self::REVIEW_PROGRESS_KEYS, array_keys($show->json('progress.0')));
        $this->assertSame(['Alpha unit', 'Beta unit', null], array_map(fn (array $row) => $row['department']['name'] ?? null, $show->json('progress')));
        $this->assertSame([1, 0, 0, 1, 0], [$show->json('progress.0.total'), $show->json('progress.0.not_started'), $show->json('progress.0.in_review'), $show->json('progress.0.submitted'), $show->json('progress.0.acknowledged')]);
        $this->assertSame([1, 1], [$show->json('progress.1.total'), $show->json('progress.1.not_started')]);
        $this->assertSame(1, $show->json('review_cycle.submitted_count'));

        $this->actAsPerformanceHr()->putJson(self::REVIEW_CYCLES_URL.'/'.$cycle->id.'/close')->assertOk()->assertJsonPath('review_cycle.status', 'closed');
        $this->assertNotNull($cycle->fresh()->closed_at);
        $this->actAsPerformanceHr()->getJson(self::REVIEW_CYCLES_URL.'/999999')->assertNotFound();
    }

    public function test_a_school_year_with_cycles_cannot_be_deleted(): void
    {
        $blockedYear = SchoolYear::factory()->create();
        $freeYear = SchoolYear::factory()->create();
        ReviewCycle::factory()->create(['school_year_id' => $blockedYear->id]);
        $adminToken = $this->createTokenFor(User::factory()->admin()->create());

        $this->withToken($adminToken)->deleteJson('/api/mis/school-years/'.$blockedYear->id)
            ->assertUnprocessable()->assertExactJson(['message' => SchoolYearController::REVIEW_CYCLES_DELETE_MESSAGE]);
        $this->withToken($adminToken)->deleteJson('/api/mis/school-years/'.$freeYear->id)->assertNoContent();
    }
}
