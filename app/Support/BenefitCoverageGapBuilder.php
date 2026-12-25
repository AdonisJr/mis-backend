<?php

namespace App\Support;

use App\Models\BenefitPlan;
use App\Models\Employee;
use Carbon\CarbonImmutable;

/** The active employees a plan covers on a date who have no enrollment of it in force. */
class BenefitCoverageGapBuilder
{
    public function __construct(private readonly BenefitPlan $plan) {}

    /** @return array<string, mixed> */
    public function build(CarbonImmutable $asOf): array
    {
        $eligibility = new BenefitEligibility($this->plan);
        $rows = Employee::active()
            ->with('department')
            ->whereIn('employment_type', $this->plan->eligible_employment_types)
            ->whereDoesntHave('benefitEnrollments', fn ($query) => $query->where('benefit_plan_id', $this->plan->id)->notEndedBefore($asOf->toDateString()))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get()
            ->filter(fn (Employee $employee) => $eligibility->isEligibleOn($employee, $asOf))
            ->map(fn (Employee $employee) => [
                'employee' => $employee->describeBrief(),
                'employment_type' => $employee->employment_type,
                'hire_date' => $employee->hire_date?->toDateString(),
            ])
            ->values()
            ->all();

        return [
            'benefit_plan' => [
                ...$this->plan->describeRef(),
                'eligible_employment_types' => $this->plan->eligible_employment_types,
                'min_service_months' => $this->plan->min_service_months,
            ],
            'as_of' => $asOf->toDateString(),
            'rows' => $rows,
            'totals' => ['employee_count' => count($rows)],
        ];
    }
}
