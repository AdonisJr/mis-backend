<?php

namespace App\Support;

use App\Http\Resources\BenefitPlanRateResource;
use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\BenefitPlanRate;
use App\Models\Employee;
use App\Models\EmployeeDependent;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The enrollments of one plan in force on a date, with the shares at that date's rate. */
class BenefitEnrollmentReportBuilder
{
    private const SHARE_KEYS = ['monthly_premium', 'employee_share', 'employer_share'];

    public function __construct(private readonly BenefitPlan $plan) {}

    /** @return array<string, mixed> */
    public function build(CarbonImmutable $asOf): array
    {
        $rate = $this->plan->findRateOn($asOf);
        $rows = $this->listEnrollments($asOf)->map(fn (BenefitEnrollment $enrollment) => $this->buildRow($enrollment, $rate))->values();

        return [
            'benefit_plan' => $this->plan->describeRef(),
            'as_of' => $asOf->toDateString(),
            'rate' => $rate === null ? null : BenefitPlanRateResource::make($rate),
            'rows' => $rows->all(),
            'totals' => $this->buildTotals($rows),
        ];
    }

    /** @return Collection<int, BenefitEnrollment> */
    private function listEnrollments(CarbonImmutable $asOf): Collection
    {
        return $this->plan->enrollments()
            ->with('employee.department', 'dependents')
            ->startedBy($asOf->toDateString())
            ->notEndedBefore($asOf->toDateString())
            ->orderBy(Employee::select('last_name')->whereColumn('employees.id', 'benefit_enrollments.employee_id'))
            ->orderBy(Employee::select('first_name')->whereColumn('employees.id', 'benefit_enrollments.employee_id'))
            ->orderBy('id')
            ->get();
    }

    /** @return array<string, mixed> */
    private function buildRow(BenefitEnrollment $enrollment, ?BenefitPlanRate $rate): array
    {
        $shares = $rate === null ? array_fill_keys(self::SHARE_KEYS, null) : (new BenefitPremiumCalculator($rate))->calculate($enrollment->dependents->count());

        return [
            'enrollment_id' => $enrollment->id,
            'employee' => $enrollment->employee->describeBrief(),
            'member_no' => $enrollment->member_no,
            'effective_date' => $enrollment->effective_date->toDateString(),
            'end_date' => $enrollment->end_date?->toDateString(),
            'covered_dependents' => $enrollment->dependents->map(fn (EmployeeDependent $dependent) => [...$dependent->describeCovered(), 'birth_date' => $dependent->birth_date->toDateString()])->values()->all(),
            ...$shares,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, int|string>
     */
    private function buildTotals(Collection $rows): array
    {
        $totals = [
            'enrollee_count' => $rows->count(),
            'dependent_count' => $rows->sum(fn (array $row) => count($row['covered_dependents'])),
        ];

        foreach (self::SHARE_KEYS as $shareKey) {
            $sum = $rows->reduce(fn (BigDecimal $total, array $row) => $total->plus($row[$shareKey] ?? '0'), BigDecimal::zero());
            $totals[$shareKey] = AssessmentCalculator::formatMoney($sum);
        }

        return $totals;
    }
}
