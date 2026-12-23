<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\PayPeriod;
use App\Models\PayrollCarriedDay;
use App\Models\PayrollDeferral;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\TaxAnnualization;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Approves a computed run: locks every input, proves the stored lines still match a fresh computation, settles the ledgers, then numbers the run.
 * Every input lock comes before the first plain read, so a MySQL snapshot cannot predate it. Runs inside the caller's transaction.
 */
class PayrollRunApproval
{
    public const OWN_APPROVAL_MESSAGE = 'A preparer of this payroll run cannot approve it. Another admin must approve it.';

    public const INPUTS_CHANGED_MESSAGE = 'The inputs changed since this run was computed. Recompute it first.';

    public const BLOCKED_MESSAGE = 'Fix or exclude the blocked employees first.';

    public const EMPTY_MESSAGE = 'The payroll run has no employees.';

    public const EARLIER_PERIOD_MESSAGE = 'Approve or cancel the payroll run of the earlier period first.';

    public const LATER_PERIOD_MESSAGE = 'A later pay period is already approved. Use an off-cycle run.';

    public const ANNUALIZED_MESSAGE = 'Employee %s is already annualized for %d. Exclude the employee or use a pay date in the next year.';

    public const NOT_COMPUTED_MESSAGE = 'Only a computed payroll run can be approved.';

    public const PERIOD_NOT_OPEN_MESSAGE = 'The pay period is not open.';

    private PayrollRun $run;

    /** @var Collection<int, PayrollRunLine> */
    private Collection $lines;

    /** @var Collection<int, PayrollLineDraft> */
    private Collection $drafts;

    /** @var Collection<int, string|null> the locked employees' payment methods by employee id */
    private Collection $paymentMethods;

    public function __construct(PayrollRun $run, private readonly User $approver)
    {
        $this->run = $run;
        $this->lines = collect();
        $this->drafts = collect();
        $this->paymentMethods = collect();
    }

    public function approve(): PayrollRun
    {
        $this->run = PayrollRun::lockForWrite($this->run->id);
        $this->rejectNotComputed();
        $this->lockInputs();
        $this->rejectUnapprovable();
        $this->rejectChangedInputs();
        $this->settleLedgers();
        $this->finalise();

        return $this->run;
    }

    private function rejectNotComputed(): void
    {
        if (! $this->run->isComputed()) {
            throw ValidationException::withMessages(['status' => self::NOT_COMPUTED_MESSAGE]);
        }
    }

    // locks run the lock order: period, employees by id, loans by id
    private function lockInputs(): void
    {
        if ($this->run->isRegular()) {
            $period = PayPeriod::lockForUpdate()->findOrFail($this->run->pay_period_id);

            if (! $period->isOpen()) {
                throw ValidationException::withMessages(['run' => self::PERIOD_NOT_OPEN_MESSAGE]);
            }
        }

        $employeeIds = $this->run->lines()->lockForUpdate()->pluck('employee_id')->map(fn ($employeeId) => (int) $employeeId)->sort()->values()->all();
        $this->paymentMethods = Employee::whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get(['id', 'payment_method'])->pluck('payment_method', 'id');
        EmployeeLoan::whereIn('employee_id', $employeeIds)->orderBy('id')->lockForUpdate()->get(['id']);
        $this->lines = $this->run->lines()->with('items')->orderBy('id')->get();
    }

    private function rejectUnapprovable(): void
    {
        if ($this->run->isPreparedBy($this->approver)) {
            throw ValidationException::withMessages(['approver' => self::OWN_APPROVAL_MESSAGE]);
        }

        if ($this->lines->isEmpty()) {
            throw ValidationException::withMessages(['run' => self::EMPTY_MESSAGE]);
        }

        if ($this->lines->contains('is_blocked', true)) {
            throw ValidationException::withMessages(['run' => self::BLOCKED_MESSAGE]);
        }

        if ($this->run->isRegular()) {
            $this->rejectOutOfOrder();
        }

        $this->rejectAnnualized();
    }

    // a stored annualization would go stale if more pay of its year were approved for the employee (MIS-57 D7)
    private function rejectAnnualized(): void
    {
        if ($this->run->isAnnualizing()) {
            return;
        }

        $year = $this->run->pay_date->year;
        $annualizedIds = TaxAnnualization::whereIn('employee_id', $this->lines->pluck('employee_id'))->where('year', $year)->pluck('employee_id');
        $annualizedLine = $this->lines->first(fn (PayrollRunLine $line) => $annualizedIds->contains($line->employee_id));

        if ($annualizedLine !== null) {
            throw ValidationException::withMessages(['run' => sprintf(self::ANNUALIZED_MESSAGE, $annualizedLine->employee_no, $year)]);
        }
    }

    private function rejectOutOfOrder(): void
    {
        $period = $this->run->payPeriod;

        if (PayrollRun::hasEditableRunBefore($period)) {
            throw ValidationException::withMessages(['run' => self::EARLIER_PERIOD_MESSAGE]);
        }

        if (PayrollRun::hasLockedRunAfter($period)) {
            throw ValidationException::withMessages(['run' => self::LATER_PERIOD_MESSAGE]);
        }
    }

    // the daily records are built here, while the period is still open
    private function rejectChangedInputs(): void
    {
        $builder = new PayrollRunBuilder($this->run);
        $this->drafts = $builder->buildDrafts($builder->listEmployeeIds());
        $isSameEmployees = $this->drafts->keys()->sort()->values()->all() === $this->lines->pluck('employee_id')->map(fn ($employeeId) => (int) $employeeId)->sort()->values()->all();
        $isSamePayDate = ! $this->run->isRegular() || $this->run->pay_date->toDateString() === $this->run->payPeriod->pay_date->toDateString();

        if (! $isSameEmployees || ! $isSamePayDate || $this->hasChangedFingerprint()) {
            throw ValidationException::withMessages(['run' => self::INPUTS_CHANGED_MESSAGE]);
        }
    }

    private function hasChangedFingerprint(): bool
    {
        return $this->lines->contains(fn (PayrollRunLine $line) => $line->fingerprint !== $this->drafts->get($line->employee_id)->buildLineAttributes()['fingerprint']);
    }

    private function settleLedgers(): void
    {
        $settlement = new PayrollYearEndSettlement($this->run);

        foreach ($this->lines as $line) {
            $this->settleDeferrals($line);

            if ($this->run->isSettlingLedgers()) {
                $this->settleCarriedDays($line);
            }

            $settlement->settle($line, $this->drafts->get($line->employee_id));
        }
    }

    // the earlier deferrals this line collected, in the order its items list them, then the new ones it defers
    private function settleDeferrals(PayrollRunLine $line): void
    {
        if ($this->run->isSettlingLedgers()) {
            $collectedItems = $line->items->where('source', PayrollRunItem::SOURCE_DEFERRED)->values();
            $openDeferrals = PayrollDeferral::where('employee_id', $line->employee_id)->whereNull('collected_line_id')->orderBy('id')->get();

            foreach ($openDeferrals->take($collectedItems->count()) as $deferral) {
                $deferral->forceFill(['collected_line_id' => $line->id])->save();
            }
        }

        foreach ($line->items->where('deferred_amount', '>', 0)->where('source', '!=', PayrollRunItem::SOURCE_LOAN) as $item) {
            PayrollDeferral::create(['employee_id' => $line->employee_id, 'payroll_run_item_id' => $item->id, 'amount' => $item->deferred_amount]);
        }
    }

    private function settleCarriedDays(PayrollRunLine $line): void
    {
        PayrollCarriedDay::where('employee_id', $line->employee_id)
            ->whereNull('settled_line_id')
            ->whereDate('date', '<=', $this->run->data_through->toDateString())
            ->update(['settled_line_id' => $line->id]);

        foreach ($this->drafts->get($line->employee_id)->listCarriedRows() as $carriedRow) {
            PayrollCarriedDay::create([...$carriedRow, 'employee_id' => $line->employee_id, 'source_line_id' => $line->id]);
        }
    }

    // the method each line is paid by is frozen from the locked employees; no bank number is stored
    private function freezePaymentMethods(): void
    {
        $lineIdsByMethod = $this->lines->groupBy(fn (PayrollRunLine $line) => $this->paymentMethods->get($line->employee_id))->map(fn (Collection $methodLines) => $methodLines->pluck('id'));

        foreach ($lineIdsByMethod as $paymentMethod => $lineIds) {
            if ($paymentMethod === '') {
                continue;
            }

            PayrollRunLine::whereIn('id', $lineIds)->update(['payment_method' => $paymentMethod]);
        }
    }

    // the number comes last, so the counter row is the last lock taken
    private function finalise(): void
    {
        $this->freezePaymentMethods();

        if ($this->run->isRegular()) {
            $this->run->payPeriod->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();
        }

        $this->run->forceFill([
            'run_number' => PayrollNumberAllocator::allocateNext(),
            'status' => PayrollRun::STATUS_APPROVED,
            'approved_by' => $this->approver->id,
            'approved_at' => now(),
        ])->save();
    }
}
