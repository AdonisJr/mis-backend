<?php

namespace Tests\Feature;

use App\Http\Controllers\PositionController;
use App\Http\Requests\StorePositionRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentContract;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class PositionCrudTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_list_filters_by_department_status_and_search(): void
    {
        $department = Department::factory()->create();
        Position::factory()->create(['title' => 'Registrar Clerk', 'department_id' => $department->id]);
        Position::factory()->inactive()->create(['title' => 'Old Clerk', 'department_id' => $department->id]);
        Position::factory()->create(['title' => 'Janitor']);

        $this->withToken($this->hrToken)->getJson(self::POSITIONS_URL)->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('positions.0.title', 'Janitor');
        $this->withToken($this->hrToken)->getJson(self::POSITIONS_URL.'?department_id='.$department->id)->assertJsonPath('meta.total', 2);
        $this->withToken($this->hrToken)->getJson(self::POSITIONS_URL.'?status=active&department_id='.$department->id)->assertJsonPath('meta.total', 1);
        $this->withToken($this->hrToken)->getJson(self::POSITIONS_URL.'?search=clerk')->assertJsonPath('meta.total', 2);
        $this->withToken($this->hrToken)->getJson(self::POSITIONS_URL.'?department_id=abc')->assertUnprocessable()->assertJsonValidationErrors('department_id');
    }

    public function test_show_returns_the_exact_keys(): void
    {
        $department = Department::factory()->create();
        $position = Position::factory()->create(['department_id' => $department->id]);

        $showResponse = $this->withToken($this->hrToken)->getJson(self::POSITIONS_URL.'/'.$position->id)->assertOk();

        $this->assertSame(self::POSITION_KEYS, array_keys($showResponse->json('position')));
        $showResponse->assertJsonPath('position.department', ['id' => $department->id, 'name' => $department->name]);
    }

    public function test_create_returns_201(): void
    {
        $department = Department::factory()->create();

        $this->withToken($this->hrToken)
            ->postJson(self::POSITIONS_URL, ['title' => self::POSITION_TITLE, 'department_id' => $department->id])
            ->assertCreated()
            ->assertJsonPath('position.title', self::POSITION_TITLE)
            ->assertJsonPath('position.department.id', $department->id)
            ->assertJsonPath('position.is_active', true);
        $this->withToken($this->hrToken)->postJson(self::POSITIONS_URL, ['title' => 'No Department'])->assertCreated()->assertJsonPath('position.department', null);
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $inactiveDepartment = Department::factory()->inactive()->create();
        $invalidCases = [
            'missing title' => [[], 'title'],
            'long title' => [['title' => str_repeat('a', 151)], 'title'],
            'unknown department' => [['title' => 'Valid', 'department_id' => 9999], 'department_id'],
            'inactive department' => [['title' => 'Valid', 'department_id' => $inactiveDepartment->id], 'department_id'],
        ];

        foreach ($invalidCases as [$invalidBody, $errorField]) {
            $this->withToken($this->hrToken)->postJson(self::POSITIONS_URL, $invalidBody)->assertUnprocessable()->assertJsonValidationErrors($errorField);
        }

        $this->assertSame(0, Position::count());
    }

    public function test_duplicate_title_is_rejected_across_departments_ignoring_case(): void
    {
        Position::factory()->create(['title' => 'Teacher I', 'department_id' => Department::factory()->create()->id]);
        $otherDepartment = Department::factory()->create();

        $this->withToken($this->hrToken)->postJson(self::POSITIONS_URL, ['title' => 'TEACHER i', 'department_id' => $otherDepartment->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.title.0', StorePositionRequest::TITLE_TAKEN_MESSAGE);
    }

    public function test_update_keeps_its_own_title_and_rejects_another(): void
    {
        $position = Position::factory()->create(['title' => 'Teacher I']);
        Position::factory()->create(['title' => 'Teacher II']);

        $this->withToken($this->hrToken)->putJson(self::POSITIONS_URL.'/'.$position->id, ['title' => 'teacher i'])->assertOk()->assertJsonPath('position.title', 'teacher i');
        $this->withToken($this->hrToken)->putJson(self::POSITIONS_URL.'/'.$position->id, ['title' => 'Teacher II'])->assertUnprocessable()->assertJsonValidationErrors('title');
    }

    public function test_update_keeps_an_inactive_current_department(): void
    {
        $inactiveDepartment = Department::factory()->inactive()->create();
        $otherInactiveDepartment = Department::factory()->inactive()->create();
        $position = Position::factory()->create(['department_id' => $inactiveDepartment->id]);

        $this->withToken($this->hrToken)->putJson(self::POSITIONS_URL.'/'.$position->id, ['title' => 'Renamed', 'department_id' => $inactiveDepartment->id])
            ->assertOk()
            ->assertJsonPath('position.department.id', $inactiveDepartment->id);
        $this->withToken($this->hrToken)->putJson(self::POSITIONS_URL.'/'.$position->id, ['title' => 'Renamed', 'department_id' => $otherInactiveDepartment->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_deactivate_and_reactivate_always_succeed(): void
    {
        $position = Position::factory()->create();
        Employee::factory()->create(['position_id' => $position->id]);

        $this->withToken($this->hrToken)->putJson(self::POSITIONS_URL.'/'.$position->id.'/deactivate')->assertOk()->assertJsonPath('position.is_active', false);
        $this->withToken($this->hrToken)->putJson(self::POSITIONS_URL.'/'.$position->id.'/reactivate')->assertOk()->assertJsonPath('position.is_active', true);
    }

    public function test_unused_position_can_be_deleted(): void
    {
        $position = Position::factory()->create();

        $this->withToken($this->hrToken)->deleteJson(self::POSITIONS_URL.'/'.$position->id)->assertNoContent();
        $this->assertModelMissing($position);
    }

    public function test_position_used_by_employee_cannot_be_deleted(): void
    {
        $position = Position::factory()->create();
        Employee::factory()->separated()->create(['position_id' => $position->id]);

        $this->withToken($this->hrToken)->deleteJson(self::POSITIONS_URL.'/'.$position->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => PositionController::USED_DELETE_MESSAGE]);
        $this->withToken($this->hrToken)->getJson(self::POSITIONS_URL.'/'.$position->id)->assertJsonPath('position.is_used', true);
    }

    public function test_position_used_by_contract_cannot_be_deleted(): void
    {
        $position = Position::factory()->create();
        EmploymentContract::factory()->create(['position_id' => $position->id]);

        $this->withToken($this->hrToken)->deleteJson(self::POSITIONS_URL.'/'.$position->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => PositionController::USED_DELETE_MESSAGE]);
    }

    public function test_missing_position_answers_404(): void
    {
        $missingUrl = self::POSITIONS_URL.'/'.self::MISSING_ID;

        $this->withToken($this->hrToken)->getJson($missingUrl)->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl, ['title' => 'Valid'])->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl.'/deactivate')->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl.'/reactivate')->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson($missingUrl)->assertNotFound();
    }
}
