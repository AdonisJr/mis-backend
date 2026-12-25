<?php

namespace App\Support;

use App\Models\BenefitPlan;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Whether a plan covers an employee on a date: by employment type, then by months of service. */
class BenefitEligibility
{
    public const EMPLOYMENT_TYPE_MESSAGE = 'The plan does not cover the employee\'s employment type.';

    public const SERVICE_MESSAGE = 'The plan needs %d month(s) of service by the effective date.';

    public function __construct(private readonly BenefitPlan $plan) {}

    public function findRefusal(Employee $employee, CarbonInterface $date): ?string
    {
        if (! in_array($employee->employment_type, $this->plan->eligible_employment_types, true)) {
            return self::EMPLOYMENT_TYPE_MESSAGE;
        }

        return $this->hasEnoughService($employee, $date) ? null : sprintf(self::SERVICE_MESSAGE, $this->plan->min_service_months);
    }

    public function isEligibleOn(Employee $employee, CarbonInterface $date): bool
    {
        return $this->findRefusal($employee, $date) === null;
    }

    // inclusive on the day the last month of service completes
    private function hasEnoughService(Employee $employee, CarbonInterface $date): bool
    {
        if ($employee->hire_date === null) {
            return $this->plan->min_service_months === 0;
        }

        $eligibleFrom = CarbonImmutable::instance($employee->hire_date)->addMonthsNoOverflow($this->plan->min_service_months);

        return $eligibleFrom->toDateString() <= $date->toDateString();
    }
}
