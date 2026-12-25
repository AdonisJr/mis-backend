<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeDependent;
use App\Support\PayrollRunApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitEnrollmentTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    private Employee $employee;

    private BenefitPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = Employee::factory()->create();
        $this->plan = $this->createMaxicareGold();
    }

    private function buildUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/benefit-enrollments';
    }

    private function enroll(array $overrides = [], ?Employee $employee = null): TestResponse
    {
        return $this->actAsHr()->postJson($this->buildUrl($employee ?? $this->employee), ['benefit_plan_id' => $this->plan->id, 'effective_date' => '2030-09-01', ...$overrides]);
    }

    private function createEnrollment(array $fields = []): BenefitEnrollment
    {
        return BenefitEnrollment::factory()->create(['employee_id' => $this->employee->id, 'benefit_plan_id' => $this->plan->id, ...$fields]);
    }

    private function end(BenefitEnrollment $enrollment, string $endDate): TestResponse
    {
        return $this->actAsHr()->putJson(self::ENROLLMENT_URL.'/'.$enrollment->id.'/end', ['end_date' => $endDate]);
    }

    private function remove(BenefitEnrollment $enrollment): TestResponse
    {
        return $this->actAsHr()->deleteJson(self::ENROLLMENT_URL.'/'.$enrollment->id);
    }

    public function test_enroll_returns_201_with_the_shares_and_audits(): void
    {
        $dependents = EmployeeDependent::factory()->count(2)->create(['employee_id' => $this->employee->id]);

        $response = $this->enroll(['member_no' => 'MX-1', 'dependent_ids' => $dependents->pluck('id')->all()])->assertCreated();

        $this->assertSame(self::ENROLLMENT_KEYS, array_keys($response->json('benefit_enrollment')));
        $response->assertJsonPath('benefit_enrollment.dependent_count', 2)
            ->assertJsonPath('benefit_enrollment.status', 'active')
            ->assertJsonPath('benefit_enrollment.share_date', '2030-09-20')
            ->assertJsonPath('benefit_enrollment.monthly_premium', '3900.00')
            ->assertJsonPath('benefit_enrollment.employee_share', '1560.00')
            ->assertJsonPath('benefit_enrollment.employer_share', '2340.00')
            ->assertJsonPath('benefit_enrollment.benefit_plan', ['id' => $this->plan->id, 'type' => 'hmo', 'provider' => 'Maxicare', 'name' => 'Gold', 'is_active' => true]);
        $this->assertSame(['benefit_enrollments'], EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_CREATE)->firstOrFail()->changed_fields);
    }

    public function test_another_employees_dependent_is_refused(): void
    {
        $foreign = EmployeeDependent::factory()->create();

        $this->enroll(['dependent_ids' => [$foreign->id]])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['dependent_ids' => [BenefitEnrollment::FOREIGN_DEPENDENT_MESSAGE]]);
        $this->assertSame(0, BenefitEnrollment::count());
    }

    public function test_enrollments_of_one_plan_do_not_overlap(): void
    {
        $enrollment = $this->createEnrollment(['effective_date' => '2030-09-01']);
        $overlap = ['effective_date' => [BenefitEnrollment::OVERLAP_MESSAGE]];

        $this->enroll()->assertUnprocessable()->assertJsonPath('errors', $overlap);
        $enrollment->forceFill(['status' => 'ended', 'end_date' => '2030-09-30'])->save();
        $this->enroll(['effective_date' => '2030-09-30'])->assertUnprocessable()->assertJsonPath('errors', $overlap);
        $this->enroll(['effective_date' => '2030-10-01'])->assertCreated();
    }

    public function test_an_inactive_plan_is_refused(): void
    {
        $this->plan->forceFill(['is_active' => false])->save();

        $this->enroll()->assertUnprocessable()->assertJsonPath('errors', ['benefit_plan_id' => [BenefitEnrollment::INACTIVE_PLAN_MESSAGE]]);
    }

    public function test_a_separated_employee_cannot_be_enrolled(): void
    {
        $this->employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-09-30'])->save();

        $this->enroll()->assertUnprocessable()->assertExactJson(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);
    }

    public function test_the_effective_date_is_not_before_the_hire_date(): void
    {
        $this->enroll(['effective_date' => '2020-01-14'])->assertUnprocessable()->assertJsonPath('errors', ['effective_date' => [BenefitEnrollment::BEFORE_HIRE_MESSAGE]]);
        $this->enroll(['effective_date' => '2020-01-15'])->assertCreated();
    }

    public function test_the_employee_list_is_newest_first_with_the_documented_keys(): void
    {
        $older = $this->createEnrollment(['effective_date' => '2029-01-01', 'end_date' => '2029-12-31', 'status' => 'ended']);
        $newer = $this->createEnrollment(['effective_date' => '2030-01-01']);

        $response = $this->actAsHr()->getJson($this->buildUrl($this->employee))->assertOk();

        $this->assertSame([$newer->id, $older->id], array_column($response->json('benefit_enrollments'), 'id'));
        $this->assertSame(self::ENROLLMENT_KEYS, array_keys($response->json('benefit_enrollments.0')));
        $response->assertJsonPath('benefit_enrollments.1.share_date', '2029-12-31');
    }

    public function test_the_plan_list_is_paginated_and_filtered_by_status(): void
    {
        BenefitEnrollment::factory()->count(15)->create(['benefit_plan_id' => $this->plan->id]);
        BenefitEnrollment::factory()->ended('2030-06-30')->create(['benefit_plan_id' => $this->plan->id]);
        $url = self::BENEFIT_PLANS_URL.'/'.$this->plan->id.'/enrollments';

        $this->actAsHr()->getJson($url)->assertOk()->assertJsonCount(15, 'benefit_enrollments')->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'per_page' => 15, 'total' => 16]);
        $this->actAsHr()->getJson($url.'?page=2')->assertJsonCount(1, 'benefit_enrollments');
        $this->actAsHr()->getJson($url.'?status=ended')->assertJsonPath('meta.total', 1);
        $this->actAsHr()->getJson($url.'?status=paused')->assertUnprocessable();
    }

    public function test_an_enrollment_ends_once(): void
    {
        $enrollment = $this->createEnrollment(['effective_date' => '2030-09-01']);

        $this->end($enrollment, '2030-08-31')->assertUnprocessable()->assertJsonPath('errors', ['end_date' => [BenefitEnrollment::END_BEFORE_START_MESSAGE]]);
        $this->end($enrollment, '2030-09-30')->assertOk()->assertJsonPath('benefit_enrollment.status', 'ended')->assertJsonPath('benefit_enrollment.end_date', '2030-09-30');
        $this->assertSame(BenefitEnrollment::ENDED_AUDIT_FIELDS, EmployeeAuditLog::firstOrFail()->changed_fields);
        $this->end($enrollment, '2030-10-31')->assertUnprocessable()->assertExactJson(['message' => BenefitEnrollment::ALREADY_ENDED_MESSAGE]);
    }

    public function test_an_employee_with_an_enrollment_cannot_be_deleted(): void
    {
        $this->createEnrollment();

        $this->actAsHr()->deleteJson(self::HR_EMPLOYEES_URL.'/'.$this->employee->id)->assertUnprocessable()->assertExactJson(['message' => HrEmployeeController::HAS_HISTORY_MESSAGE]);
    }

    public function test_the_effective_date_is_after_the_last_approved_period(): void
    {
        $employee = $this->createFullFortnightEmployee();
        $this->createPostedRun();

        $this->enroll(['effective_date' => '2030-09-15'], $employee)->assertUnprocessable()->assertJsonPath('errors', ['effective_date' => [BenefitEnrollment::EFFECTIVE_DATE_LOCKED_MESSAGE]]);
        $this->enroll(['effective_date' => '2030-09-16'], $employee)->assertCreated();
    }

    public function test_the_end_date_is_not_before_the_last_approved_period_that_charged_it(): void
    {
        $this->employee = $this->createFullFortnightEmployee();
        $enrollment = $this->createEnrollment();
        $this->createPostedRun();

        $this->end($enrollment, '2030-09-14')->assertUnprocessable()->assertJsonPath('errors', ['end_date' => [BenefitEnrollment::END_DATE_LOCKED_MESSAGE]]);
        $this->end($enrollment, '2030-09-15')->assertOk();
    }

    public function test_only_an_enrollment_no_approved_run_used_is_deleted(): void
    {
        $this->employee = $this->createFullFortnightEmployee();
        $unused = $this->createEnrollment();
        $unused->dependents()->attach(EmployeeDependent::factory()->create(['employee_id' => $this->employee->id]));

        $this->remove($unused)->assertNoContent();
        $this->assertSame(0, DB::table('benefit_enrollment_dependents')->count());
        $this->assertSame(['benefit_enrollments'], EmployeeAuditLog::firstOrFail()->changed_fields);

        $computedOnly = $this->createEnrollment();
        $run = $this->createComputedRun();
        $this->remove($computedOnly)->assertNoContent();
        $this->approveViaApi($run)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::INPUTS_CHANGED_MESSAGE);

        $used = $this->createEnrollment();
        $this->approveViaApi($this->computeRun($run))->assertOk();
        $this->remove($used)->assertUnprocessable()->assertExactJson(['message' => BenefitEnrollment::USED_DELETE_MESSAGE]);
    }
}
