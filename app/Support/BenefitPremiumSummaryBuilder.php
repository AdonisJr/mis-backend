<?php

namespace App\Support;

use App\Models\BenefitPlan;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The premiums the posted runs of one month charged, per plan. A shortfall the employee still owes counts as charged. */
class BenefitPremiumSummaryBuilder
{
    public function __construct(private readonly int $year, private readonly int $month) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $monthStart = CarbonImmutable::create($this->year, $this->month, 1);
        $items = $this->listItems($monthStart->toDateString());
        $rows = $items->groupBy(fn (PayrollRunItem $item) => $item->benefitEnrollment->benefit_plan_id)
            ->map(fn (Collection $planItems) => [$planItems->first()->benefitEnrollment->plan, $planItems])
            ->sortBy(fn (array $group) => [$group[0]->provider, $group[0]->name, $group[0]->id])
            ->map(fn (array $group) => $this->buildRow($group[0], $group[1]))
            ->values()
            ->all();

        return [
            'month' => $monthStart->format('Y-m'),
            'run_count' => PayrollRun::query()->postedInMonth($monthStart->toDateString())->count(),
            'rows' => $rows,
            'totals' => $this->buildFigures($items),
        ];
    }

    /** @return Collection<int, PayrollRunItem> */
    private function listItems(string $monthStart): Collection
    {
        return PayrollRunItem::whereNotNull('benefit_enrollment_id')
            ->whereHas('line.run', fn ($runQuery) => $runQuery->postedInMonth($monthStart))
            ->with('benefitEnrollment.plan')
            ->get();
    }

    /**
     * @param  Collection<int, PayrollRunItem>  $planItems
     * @return array<string, mixed>
     */
    private function buildRow(BenefitPlan $plan, Collection $planItems): array
    {
        return ['benefit_plan' => $plan->describeRef(), ...$this->buildFigures($planItems)];
    }

    /**
     * @param  Collection<int, PayrollRunItem>  $items
     * @return array{enrollee_count: int, employee_share: string, employer_share: string, total_premium: string}
     */
    private function buildFigures(Collection $items): array
    {
        $employeeShare = $items->where('kind', PayrollRunItem::KIND_DEDUCTION)
            ->reduce(fn (BigDecimal $total, PayrollRunItem $item) => $total->plus($item->amount)->plus($item->deferred_amount), BigDecimal::zero());
        $employerShare = $items->where('kind', PayrollRunItem::KIND_EMPLOYER_COST)
            ->reduce(fn (BigDecimal $total, PayrollRunItem $item) => $total->plus($item->amount), BigDecimal::zero());

        return [
            'enrollee_count' => $items->pluck('benefit_enrollment_id')->unique()->count(),
            'employee_share' => AssessmentCalculator::formatMoney($employeeShare),
            'employer_share' => AssessmentCalculator::formatMoney($employerShare),
            'total_premium' => AssessmentCalculator::formatMoney($employeeShare->plus($employerShare)),
        ];
    }
}
