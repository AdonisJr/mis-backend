<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Models\Application;
use App\Models\Employee;
use App\Models\EmployeeOnboardingChecklist;
use App\Models\EmployeeOnboardingChecklistItem;
use App\Models\OnboardingChecklistTemplate;
use App\Models\OnboardingChecklistTemplateItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class OnboardingChecklistTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    private function employeeChecklistUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/onboarding-checklist';
    }

    private function createTemplateWithItems(int $itemCount = 2): OnboardingChecklistTemplate
    {
        $template = OnboardingChecklistTemplate::factory()->create(['name' => 'Staff onboarding']);

        foreach (range(1, $itemCount) as $sortOrder) {
            OnboardingChecklistTemplateItem::factory()->create(['template_id' => $template->id, 'label' => 'Step '.$sortOrder, 'sort_order' => $sortOrder]);
        }

        return $template;
    }

    private function createChecklistFor(Employee $employee, int $itemCount = 2): EmployeeOnboardingChecklist
    {
        return $this->createTemplateWithItems($itemCount)->instantiateFor($employee);
    }

    public function test_create_snapshots_the_template_into_a_checklist(): void
    {
        $employee = Employee::factory()->create();
        $template = $this->createTemplateWithItems();

        $createResponse = $this->withToken($this->hrToken)->postJson($this->employeeChecklistUrl($employee), ['onboarding_template_id' => $template->id])->assertCreated()
            ->assertJsonPath('onboarding_checklist.employee_id', $employee->id)
            ->assertJsonPath('onboarding_checklist.template_name', 'Staff onboarding')
            ->assertJsonPath('onboarding_checklist.pending_count', 2)
            ->assertJsonCount(2, 'onboarding_checklist.items')
            ->assertJsonPath('onboarding_checklist.items.0.label', 'Step 1')
            ->assertJsonPath('onboarding_checklist.items.0.is_done', false)
            ->assertJsonPath('onboarding_checklist.items.0.done_by', null);

        $this->assertSame(self::CHECKLIST_KEYS, array_keys($createResponse->json('onboarding_checklist')));
        $this->assertSame(self::CHECKLIST_ITEM_KEYS, array_keys($createResponse->json('onboarding_checklist.items.0')));
        $this->withToken($this->hrToken)->getJson($this->employeeChecklistUrl($employee))->assertOk()->assertJsonPath('onboarding_checklist.id', $createResponse->json('onboarding_checklist.id'));
    }

    public function test_a_second_checklist_for_the_same_employee_is_refused(): void
    {
        $employee = Employee::factory()->create();
        $this->createChecklistFor($employee);
        $template = OnboardingChecklistTemplate::factory()->create();

        $this->withToken($this->hrToken)->postJson($this->employeeChecklistUrl($employee), ['onboarding_template_id' => $template->id])
            ->assertUnprocessable()->assertJsonPath('errors.employee.0', EmployeeOnboardingChecklist::CHECKLIST_EXISTS_MESSAGE);

        $this->assertSame(1, EmployeeOnboardingChecklist::count());
    }

    public function test_a_separated_employee_gets_no_checklist(): void
    {
        $employee = Employee::factory()->separated()->create();
        $template = $this->createTemplateWithItems();

        $this->withToken($this->hrToken)->postJson($this->employeeChecklistUrl($employee), ['onboarding_template_id' => $template->id])
            ->assertUnprocessable()->assertJsonPath('errors.employee.0', HrEmployeeController::SEPARATED_EDIT_MESSAGE);

        $this->withToken($this->hrToken)->postJson($this->employeeChecklistUrl(Employee::factory()->create()), ['onboarding_template_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('onboarding_template_id');
        $this->assertSame(0, EmployeeOnboardingChecklist::count());
    }

    public function test_an_employee_without_a_checklist_answers_null(): void
    {
        $this->withToken($this->hrToken)->getJson($this->employeeChecklistUrl(Employee::factory()->create()))->assertOk()->assertExactJson(['onboarding_checklist' => null]);
    }

    public function test_marking_an_item_done_records_today_and_the_actor(): void
    {
        $checklist = $this->createChecklistFor(Employee::factory()->create());
        $item = $checklist->items()->first();
        $this->travelTo('2090-08-05 11:00:00');

        $this->withToken($this->hrToken)->putJson(self::CHECKLIST_ITEMS_URL.'/'.$item->id, ['is_done' => true])->assertOk()
            ->assertJsonPath('onboarding_checklist.pending_count', 1)
            ->assertJsonPath('onboarding_checklist.items.0.is_done', true)
            ->assertJsonPath('onboarding_checklist.items.0.done_on', '2090-08-05')
            ->assertJsonPath('onboarding_checklist.items.0.done_by.id', User::where('email', 'hr@school.test')->value('id'));
    }

    public function test_marking_an_item_pending_again_clears_the_date_and_the_actor(): void
    {
        $item = $this->createChecklistFor(Employee::factory()->create())->items()->first();
        $this->withToken($this->hrToken)->putJson(self::CHECKLIST_ITEMS_URL.'/'.$item->id, ['is_done' => true])->assertOk();

        $this->withToken($this->hrToken)->putJson(self::CHECKLIST_ITEMS_URL.'/'.$item->id, ['is_done' => false])->assertOk()
            ->assertJsonPath('onboarding_checklist.pending_count', 2)
            ->assertJsonPath('onboarding_checklist.items.0.is_done', false)
            ->assertJsonPath('onboarding_checklist.items.0.done_on', null)
            ->assertJsonPath('onboarding_checklist.items.0.done_by', null);

        $this->assertNull($item->fresh()->done_by_user_id);
    }

    public function test_marking_the_same_state_again_keeps_the_first_date_and_person(): void
    {
        $item = $this->createChecklistFor(Employee::factory()->create())->items()->first();
        $this->travelTo('2090-08-05 11:00:00');
        $this->withToken($this->hrToken)->putJson(self::CHECKLIST_ITEMS_URL.'/'.$item->id, ['is_done' => true])->assertOk();
        $firstActorId = $item->fresh()->done_by_user_id;

        $this->travelTo('2090-08-09 11:00:00');
        $this->app->make('auth')->forgetGuards();
        $adminToken = $this->createTokenFor(User::factory()->admin()->create(['email' => 'second@admin.test']));
        $this->withToken($adminToken)->putJson(self::CHECKLIST_ITEMS_URL.'/'.$item->id, ['is_done' => true])->assertOk()->assertJsonPath('onboarding_checklist.items.0.done_on', '2090-08-05');

        $this->assertSame($firstActorId, $item->fresh()->done_by_user_id);
    }

    public function test_the_list_filters_pending_and_complete_and_searches_the_employee(): void
    {
        $pendingEmployee = Employee::factory()->create(['last_name' => 'Pending', 'employee_no' => 'FEMP-0001']);
        $completeEmployee = Employee::factory()->create(['last_name' => 'Complete', 'employee_no' => 'FEMP-0002']);
        $this->createChecklistFor($pendingEmployee);
        $completeChecklist = $this->createChecklistFor($completeEmployee, 1);
        $completeChecklist->items()->first()->markDone(User::factory()->hr()->create());

        $listResponse = $this->withToken($this->hrToken)->getJson(self::ONBOARDING_CHECKLISTS_URL)->assertOk()
            ->assertJsonCount(2, 'onboarding_checklists')->assertJsonPath('onboarding_checklists.0.employee.last_name', 'Complete')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 2]);
        $this->assertSame(self::CHECKLIST_ROW_KEYS, array_keys($listResponse->json('onboarding_checklists.0')));
        $this->assertSame([1, 0], [$listResponse->json('onboarding_checklists.0.item_count'), $listResponse->json('onboarding_checklists.0.pending_count')]);
        $this->assertNull($listResponse->json('onboarding_checklists.0.employee.department'));

        $this->withToken($this->hrToken)->getJson(self::ONBOARDING_CHECKLISTS_URL.'?status=pending')->assertOk()->assertJsonCount(1, 'onboarding_checklists')->assertJsonPath('onboarding_checklists.0.employee.last_name', 'Pending');
        $this->withToken($this->hrToken)->getJson(self::ONBOARDING_CHECKLISTS_URL.'?status=complete')->assertOk()->assertJsonCount(1, 'onboarding_checklists')->assertJsonPath('onboarding_checklists.0.employee.last_name', 'Complete');
        $this->withToken($this->hrToken)->getJson(self::ONBOARDING_CHECKLISTS_URL.'?search=femp-0002')->assertOk()->assertJsonCount(1, 'onboarding_checklists');
        $this->withToken($this->hrToken)->getJson(self::ONBOARDING_CHECKLISTS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_deleting_the_employee_cascades_the_checklist_and_unlinks_the_hired_application(): void
    {
        $employee = Employee::factory()->create();
        $checklist = $this->createChecklistFor($employee);
        $application = Application::factory()->atStage('hired')->create(['hired_employee_id' => $employee->id]);

        $this->withToken($this->hrToken)->deleteJson(self::HR_EMPLOYEES_URL.'/'.$employee->id)->assertNoContent();

        $this->assertDatabaseMissing('employee_onboarding_checklists', ['id' => $checklist->id]);
        $this->assertSame(0, EmployeeOnboardingChecklistItem::count());
        $this->assertNull($application->fresh()->hired_employee_id);
    }

    public function test_unknown_ids_answer_404_after_validation(): void
    {
        $template = $this->createTemplateWithItems();

        $this->withToken($this->hrToken)->putJson(self::CHECKLIST_ITEMS_URL.'/999999', [])->assertUnprocessable()->assertJsonValidationErrors('is_done');
        $this->withToken($this->hrToken)->putJson(self::CHECKLIST_ITEMS_URL.'/999999', ['is_done' => true])->assertNotFound();
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/999999/onboarding-checklist', [])->assertUnprocessable();
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/999999/onboarding-checklist', ['onboarding_template_id' => $template->id])->assertNotFound();
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/999999/onboarding-checklist')->assertNotFound();
    }
}
