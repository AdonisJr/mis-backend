<?php

namespace Tests\Feature\Concerns;

use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\Employee;
use App\Models\EmployeeDependent;

trait InteractsWithBenefits
{
    // brings InteractsWithHr with it; using that trait twice makes PHP reject its derived constants
    use InteractsWithPayrollPosting;

    private const BENEFIT_PLANS_URL = self::HR_URL.'/benefit-plans';

    private const DEPENDENT_URL = self::HR_URL.'/employee-dependents';

    private const ENROLLMENT_URL = self::HR_URL.'/benefit-enrollments';

    private const ENROLLMENT_REPORT_URL = self::HR_URL.'/benefit-reports/enrollments';

    private const PREMIUM_SUMMARY_URL = self::HR_URL.'/benefit-reports/premium-summary';

    private const COVERAGE_GAPS_URL = self::HR_URL.'/benefit-reports/coverage-gaps';

    private const BENEFIT_ROUTES = [
        'GET api/mis/hr/employees/{id}/dependents', 'POST api/mis/hr/employees/{id}/dependents',
        'PUT api/mis/hr/employee-dependents/{id}', 'DELETE api/mis/hr/employee-dependents/{id}',
        'GET api/mis/hr/benefit-plans', 'POST api/mis/hr/benefit-plans',
        'GET api/mis/hr/benefit-plans/{id}', 'PUT api/mis/hr/benefit-plans/{id}', 'DELETE api/mis/hr/benefit-plans/{id}',
        'PUT api/mis/hr/benefit-plans/{id}/deactivate', 'PUT api/mis/hr/benefit-plans/{id}/reactivate',
        'POST api/mis/hr/benefit-plans/{id}/rates', 'GET api/mis/hr/benefit-plans/{id}/enrollments',
        'GET api/mis/hr/employees/{id}/benefit-enrollments', 'POST api/mis/hr/employees/{id}/benefit-enrollments',
        'PUT api/mis/hr/benefit-enrollments/{id}/end', 'DELETE api/mis/hr/benefit-enrollments/{id}',
        'GET api/mis/hr/benefit-reports/enrollments', 'GET api/mis/hr/benefit-reports/premium-summary', 'GET api/mis/hr/benefit-reports/coverage-gaps',
    ];

    private const DEPENDENT_KEYS = ['id', 'employee_id', 'last_name', 'first_name', 'middle_name', 'relationship', 'birth_date', 'sex', 'is_pwd', 'is_covered', 'created_at', 'updated_at'];

    private const RATE_KEYS = ['id', 'effective_from', 'member_premium', 'dependent_premium', 'employer_share_percent', 'employee_share_percent', 'created_at'];

    private const PLAN_KEYS = ['id', 'type', 'provider', 'name', 'coverage_period', 'eligible_employment_types', 'min_service_months', 'is_active', 'current_rate', 'active_enrollment_count', 'created_at', 'updated_at'];

    private const PLAN_DETAIL_KEYS = [...self::PLAN_KEYS, 'rates'];

    private const ENROLLMENT_KEYS = [
        'id', 'employee', 'benefit_plan', 'member_no', 'effective_date', 'end_date', 'status', 'covered_dependents', 'dependent_count', 'share_date',
        'monthly_premium', 'employee_share', 'employer_share', 'created_at', 'updated_at',
    ];

    private const ENROLLMENT_REPORT_KEYS = ['benefit_plan', 'as_of', 'rate', 'rows', 'totals'];

    private const ENROLLMENT_REPORT_ROW_KEYS = ['enrollment_id', 'employee', 'member_no', 'effective_date', 'end_date', 'covered_dependents', 'monthly_premium', 'employee_share', 'employer_share'];

    private const PREMIUM_SUMMARY_KEYS = ['month', 'run_count', 'rows', 'totals'];

    private const PREMIUM_SUMMARY_ROW_KEYS = ['benefit_plan', 'enrollee_count', 'employee_share', 'employer_share', 'total_premium'];

    private const COVERAGE_GAP_KEYS = ['benefit_plan', 'as_of', 'rows', 'totals'];

    private const COVERAGE_GAP_ROW_KEYS = ['employee', 'employment_type', 'hire_date'];

    private ?BenefitPlan $maxicarePlan = null;

    /** @param array<string, mixed> $planFields */
    private function createMaxicareGold(array $planFields = []): BenefitPlan
    {
        return BenefitPlan::factory()
            ->withRate(['member_premium' => '1500.00', 'dependent_premium' => '1200.00', 'employer_share_percent' => '60.00', 'employee_share_percent' => '40.00'])
            ->create(['provider' => 'Maxicare', 'name' => 'Gold', ...$planFields]);
    }

    private function enrollWithDependents(Employee $employee, int $dependentCount): BenefitEnrollment
    {
        $this->maxicarePlan ??= $this->createMaxicareGold();
        $enrollment = BenefitEnrollment::factory()->create(['employee_id' => $employee->id, 'benefit_plan_id' => $this->maxicarePlan->id]);
        $enrollment->dependents()->attach(EmployeeDependent::factory()->count($dependentCount)->create(['employee_id' => $employee->id]));

        return $enrollment;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildPlanPayload(array $overrides = []): array
    {
        return [
            'type' => BenefitPlan::TYPE_HMO,
            'provider' => 'Maxicare',
            'name' => 'Gold',
            'coverage_period' => '2030',
            'eligible_employment_types' => ['regular'],
            'min_service_months' => 0,
            'rate' => ['effective_from' => '2030-01-01', 'member_premium' => '1500.00', 'dependent_premium' => '1200.00', 'employer_share_percent' => '60.00', 'employee_share_percent' => '40.00'],
            ...$overrides,
        ];
    }
}
