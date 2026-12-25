<?php

namespace Tests\Feature;

use App\Models\BenefitPlan;
use App\Models\Employee;
use App\Support\BenefitEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitEligibilityTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function enroll(Employee $employee, BenefitPlan $plan, string $effectiveDate): TestResponse
    {
        return $this->actAsHr()->postJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/benefit-enrollments', ['benefit_plan_id' => $plan->id, 'effective_date' => $effectiveDate]);
    }

    public function test_an_employment_type_outside_the_plan_is_refused(): void
    {
        $employee = Employee::factory()->create(['employment_type' => 'contractual']);

        $this->enroll($employee, $this->createMaxicareGold(), '2030-09-01')
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['benefit_plan_id' => [BenefitEligibility::EMPLOYMENT_TYPE_MESSAGE]]);
    }

    public function test_the_months_of_service_count_from_the_hire_date_inclusive(): void
    {
        $employee = Employee::factory()->create(['hire_date' => '2030-01-15']);
        $plan = $this->createMaxicareGold(['min_service_months' => 6]);

        $this->enroll($employee, $plan, '2030-07-14')
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['benefit_plan_id' => [sprintf(BenefitEligibility::SERVICE_MESSAGE, 6)]]);
        $this->enroll($employee, $plan, '2030-07-15')->assertCreated();
    }

    public function test_a_missing_hire_date_passes_only_without_a_service_minimum(): void
    {
        $employee = Employee::factory()->create(['hire_date' => null]);

        $this->enroll($employee, $this->createMaxicareGold(['min_service_months' => 6]), '2030-09-01')->assertUnprocessable()->assertJsonValidationErrors('benefit_plan_id');
        $this->enroll($employee, BenefitPlan::factory()->withRate()->create(), '2030-09-01')->assertCreated();
    }

    public function test_any_listed_type_passes_without_a_service_minimum(): void
    {
        $employee = Employee::factory()->create(['employment_type' => 'part_time', 'hire_date' => '2030-09-01']);

        $this->enroll($employee, $this->createMaxicareGold(['eligible_employment_types' => ['regular', 'part_time']]), '2030-09-01')->assertCreated();
    }

    public function test_the_service_month_does_not_overflow_a_short_month(): void
    {
        $employee = Employee::factory()->create(['hire_date' => '2030-01-31']);

        $this->enroll($employee, $this->createMaxicareGold(['min_service_months' => 1]), '2030-02-28')->assertCreated();
    }
}
