<?php

namespace App\Support;

use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Builds and stores a run's lines and items. The caller holds the run lock and the transaction. */
class PayrollRunBuilder
{
    public function __construct(private readonly PayrollRun $run) {}

    /** @return list<int> */
    public function listEmployeeIds(): array
    {
        return (new PayrollInputLoader(new PayrollRunContext($this->run)))->listEmployeeIds();
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, PayrollLineDraft> keyed by employee id; the run is not written
     */
    public function buildDrafts(array $employeeIds): Collection
    {
        $context = new PayrollRunContext($this->run);
        $context->assertReady();
        $calculator = new PayrollLineCalculator($context);

        return (new PayrollInputLoader($context))->load($employeeIds)->map(fn (PayrollEmployeeInputs $inputs) => $calculator->calculate($inputs));
    }

    public function computeAll(User $actor): void
    {
        // a final pay run keeps the separation date it was created with
        if (! $this->run->isFinalPay()) {
            $this->run->forceFill(['data_through' => CarbonImmutable::yesterday()->toDateString()]);
        }

        if ($this->run->isRegular()) {
            $this->run->forceFill(['pay_date' => $this->run->payPeriod->pay_date->toDateString()]);
        }

        $this->run->save();
        $drafts = $this->buildDrafts($this->listEmployeeIds());

        $this->run->lines()->delete();
        $drafts->each(fn (PayrollLineDraft $draft) => $this->storeLine($draft));
        $this->run->forceFill(['status' => PayrollRun::STATUS_COMPUTED, 'computed_by' => $actor->id, 'computed_at' => now()]);
        $this->refreshTotals();
    }

    // keeps the run's stored data date, so every line of the run has one cut-off
    public function computeEmployee(int $employeeId): void
    {
        $draft = $this->buildDrafts([$employeeId])->get($employeeId);

        $this->run->lines()->where('employee_id', $employeeId)->delete();

        if ($draft !== null) {
            $this->storeLine($draft);
        }

        $this->refreshTotals();
    }

    public function removeEmployee(int $employeeId): void
    {
        $this->run->lines()->where('employee_id', $employeeId)->delete();
        $this->refreshTotals();
    }

    public function refreshTotals(): void
    {
        $lines = $this->run->lines()->get();
        $totals = [];

        foreach (PayrollRun::TOTAL_ATTRIBUTES as $attribute) {
            $totals[$attribute] = AssessmentCalculator::formatMoney($lines->reduce(fn (BigDecimal $total, PayrollRunLine $line) => $total->plus($line->{$attribute}), BigDecimal::zero()));
        }

        $this->run->forceFill([...$totals, 'employee_count' => $lines->count()])->save();
        $this->run->unsetRelation('lines');
    }

    private function storeLine(PayrollLineDraft $draft): PayrollRunLine
    {
        $line = $this->run->lines()->create($draft->buildLineAttributes());

        foreach ($draft->listItems() as $item) {
            $line->items()->create($item);
        }

        return $line;
    }
}
