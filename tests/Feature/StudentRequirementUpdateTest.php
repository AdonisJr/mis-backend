<?php

namespace Tests\Feature;

use App\Http\Controllers\StudentController;
use App\Http\Requests\UpdateStudentRequirementRequest;
use App\Models\RequirementType;
use App\Models\Student;
use App\Models\StudentRequirement;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class StudentRequirementUpdateTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    private User $registrar;

    private string $registrarToken;

    private RequirementType $requirementType;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFeeFixtures();
        $this->registrar = User::factory()->registrar()->create(['name' => 'Rita Registrar']);
        $this->registrarToken = $this->createTokenFor($this->registrar);
        $this->requirementType = $this->createType(self::BAPTISMAL);
        $this->student = Student::factory()->create();
    }

    public function test_submit_sets_date_receiver_and_history(): void
    {
        $yesterday = now()->subDay()->toDateString();

        $updateResponse = $this->saveItem($this->buildItemPayload(['status' => 'submitted', 'date_submitted' => $yesterday, 'is_original' => true]))->assertOk();

        $item = $updateResponse->json('requirement');
        $this->assertSame(self::ITEM_KEYS, array_keys($item));
        $this->assertSame('submitted', $item['status']);
        $this->assertSame($yesterday, $item['date_submitted']);
        $this->assertTrue($item['is_original']);
        $this->assertSame(['id' => $this->registrar->id, 'name' => 'Rita Registrar'], $item['received_by']);
        $this->assertCount(1, $item['history']);
        $this->assertSame(
            ['old_status' => 'pending', 'new_status' => 'submitted', 'changed_fields' => ['date_submitted', 'is_original'], 'user' => ['id' => $this->registrar->id, 'name' => 'Rita Registrar']],
            collect($item['history'][0])->only(['old_status', 'new_status', 'changed_fields', 'user'])->all(),
        );
        $updateResponse->assertJsonPath('incomplete_requirements_count', 0);
    }

    public function test_waive_requires_remark(): void
    {
        foreach ([null, '', '   '] as $blankRemark) {
            $this->saveItem($this->buildItemPayload(['status' => 'waived', 'remarks' => $blankRemark]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.remarks.0', UpdateStudentRequirementRequest::WAIVE_REMARK_MESSAGE);
        }

        $this->saveItem($this->buildItemPayload(['status' => 'waived', 'remarks' => 'Principal approved']))
            ->assertOk()
            ->assertJsonPath('requirement.status', 'waived')
            ->assertJsonPath('requirement.remarks', 'Principal approved')
            ->assertJsonPath('incomplete_requirements_count', 0);
    }

    public function test_waive_clears_date_and_received_by(): void
    {
        $this->saveItem($this->buildItemPayload(['status' => 'submitted', 'date_submitted' => now()->toDateString()]))->assertOk();

        $waiveResponse = $this->saveItem($this->buildItemPayload(['status' => 'waived', 'remarks' => 'Lost in a fire', 'date_submitted' => now()->toDateString()]))->assertOk();

        $waiveResponse->assertJsonPath('requirement.date_submitted', null)->assertJsonPath('requirement.received_by', null);
        $this->assertDatabaseHas('student_requirements', ['status' => 'waived', 'date_submitted' => null, 'received_by_user_id' => null]);
    }

    public function test_submitted_requires_a_date(): void
    {
        $this->saveItem($this->buildItemPayload(['status' => 'submitted']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_submitted.0', UpdateStudentRequirementRequest::DATE_REQUIRED_MESSAGE);
        $this->saveItem($this->buildItemPayload(['status' => 'submitted', 'date_submitted' => '15/06/2030']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_submitted']);
        $this->assertDatabaseCount('student_requirements', 0);
    }

    public function test_date_submitted_today_is_accepted_and_tomorrow_rejected(): void
    {
        $this->saveItem($this->buildItemPayload(['status' => 'submitted', 'date_submitted' => now()->addDay()->toDateString()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_submitted']);

        $this->saveItem($this->buildItemPayload(['status' => 'submitted', 'date_submitted' => now()->toDateString()]))
            ->assertOk()
            ->assertJsonPath('requirement.date_submitted', now()->toDateString());
    }

    public function test_back_to_pending_clears_received_by_and_date(): void
    {
        $this->saveItem($this->buildItemPayload(['status' => 'submitted', 'date_submitted' => now()->toDateString()]))->assertOk();

        $pendingResponse = $this->saveItem($this->buildItemPayload(['status' => 'pending', 'date_submitted' => now()->toDateString()]))->assertOk();

        $pendingResponse->assertJsonPath('requirement.status', 'pending')
            ->assertJsonPath('requirement.received_by', null)
            ->assertJsonPath('requirement.date_submitted', null)
            ->assertJsonPath('requirement.history.0.old_status', 'submitted')
            ->assertJsonPath('requirement.history.0.new_status', 'pending')
            ->assertJsonPath('requirement.history.0.changed_fields', ['date_submitted'])
            ->assertJsonPath('incomplete_requirements_count', 1);
    }

    public function test_a_field_only_change_writes_one_history_row_with_that_field(): void
    {
        $submitted = $this->buildItemPayload(['status' => 'submitted', 'date_submitted' => now()->toDateString()]);
        $this->saveItem($submitted)->assertOk();

        $editResponse = $this->saveItem([...$submitted, 'remarks' => 'Photocopy only'])->assertOk();

        $this->assertCount(2, $editResponse->json('requirement.history'));
        $editResponse->assertJsonPath('requirement.history.0.old_status', 'submitted')
            ->assertJsonPath('requirement.history.0.new_status', 'submitted')
            ->assertJsonPath('requirement.history.0.changed_fields', ['remarks']);
    }

    public function test_a_save_that_changes_nothing_writes_no_record_and_no_event(): void
    {
        $this->saveItem($this->buildItemPayload())->assertOk()->assertJsonPath('requirement.status', 'pending')->assertJsonPath('requirement.history', []);
        $this->assertDatabaseCount('student_requirements', 0);

        $submitted = $this->buildItemPayload(['status' => 'submitted', 'date_submitted' => now()->toDateString()]);
        $this->saveItem($submitted)->assertOk();
        $this->saveItem($submitted)->assertOk()->assertJsonCount(1, 'requirement.history');

        $this->assertDatabaseCount('student_requirement_events', 1);
    }

    public function test_update_refuses_type_that_does_not_apply(): void
    {
        $transfereeType = $this->createType(['code' => 'TRNS', 'applies_to' => 'transferee']);

        $this->withToken($this->registrarToken)
            ->putJson($this->itemUrl($this->student, $transfereeType), $this->buildItemPayload(['status' => 'waived', 'remarks' => 'x']))
            ->assertUnprocessable()
            ->assertExactJson(self::NOT_APPLICABLE_BODY);
        $this->assertDatabaseCount('student_requirements', 0);
        $this->assertDatabaseCount('student_requirement_events', 0);
    }

    public function test_update_refuses_inactive_type(): void
    {
        $this->requirementType->forceFill(['is_active' => false])->save();

        $this->saveItem($this->buildItemPayload(['status' => 'waived', 'remarks' => 'x']))
            ->assertUnprocessable()
            ->assertExactJson(self::NOT_APPLICABLE_BODY);
        $this->assertDatabaseCount('student_requirements', 0);
    }

    public function test_missing_student_or_type_returns_404(): void
    {
        $this->withToken($this->registrarToken)
            ->putJson(self::STUDENTS_URL.'/'.self::MISSING_ID.'/requirements/'.$this->requirementType->id, $this->buildItemPayload())
            ->assertNotFound();
        $this->withToken($this->registrarToken)
            ->putJson($this->checklistUrl($this->student).'/'.self::MISSING_ID, $this->buildItemPayload())
            ->assertNotFound();
    }

    public function test_received_by_is_kept_when_another_user_saves_again(): void
    {
        $submitted = $this->buildItemPayload(['status' => 'submitted', 'date_submitted' => now()->toDateString()]);
        $this->saveItem($submitted)->assertOk();
        $otherRegistrar = User::factory()->registrar()->create(['name' => 'Omar Other']);
        // the guard caches the first request's user inside one test
        $this->app['auth']->forgetGuards();

        $this->withToken($this->createTokenFor($otherRegistrar))
            ->putJson($this->itemUrl($this->student, $this->requirementType), [...$submitted, 'remarks' => 'Checked again'])
            ->assertOk()
            ->assertJsonPath('requirement.received_by', ['id' => $this->registrar->id, 'name' => 'Rita Registrar'])
            ->assertJsonPath('requirement.history.0.user.name', 'Omar Other');
    }

    public function test_second_save_updates_the_same_record(): void
    {
        $this->saveItem($this->buildItemPayload(['status' => 'waived', 'remarks' => 'First']))->assertOk();
        $this->saveItem($this->buildItemPayload(['status' => 'waived', 'remarks' => 'Second']))->assertOk();

        $this->assertDatabaseCount('student_requirements', 1);
        $this->assertSame('Second', StudentRequirement::firstOrFail()->remarks);
        // the unique index is the backstop for two writers that pass the student lock on a database that cannot lock rows
        $this->assertThrows(
            fn () => StudentRequirement::factory()->create(['student_id' => $this->student->id, 'requirement_type_id' => $this->requirementType->id]),
            UniqueConstraintViolationException::class,
        );
    }

    public function test_student_with_requirement_records_cannot_be_deleted(): void
    {
        $this->saveItem($this->buildItemPayload(['status' => 'waived', 'remarks' => 'Kept']))->assertOk();

        $this->withToken($this->adminToken)
            ->deleteJson(self::STUDENTS_URL.'/'.$this->student->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => StudentController::REQUIREMENTS_DELETE_MESSAGE]);
        $this->assertDatabaseHas('students', ['id' => $this->student->id]);
    }

    /**
     * @param  array<string, mixed>  $itemPayload
     */
    private function saveItem(array $itemPayload): TestResponse
    {
        return $this->withToken($this->registrarToken)->putJson($this->itemUrl($this->student, $this->requirementType), $itemPayload);
    }
}
