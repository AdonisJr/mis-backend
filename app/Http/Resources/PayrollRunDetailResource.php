<?php

namespace App\Http\Resources;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\PayrollRunMember;
use App\Support\PayrollRunBuilder;
use App\Support\PayrollVarianceChecker;
use App\Support\UnpostedEventFinder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** The run header plus its review table; the lines, exclusions and adjustments are read here. */
class PayrollRunDetailResource extends PayrollRunResource
{
    private const POSTING_STATE_POSTED = 'posted';

    private const POSTING_STATE_PENDING = 'pending';

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $checker = new PayrollVarianceChecker($this->resource);
        $lines = $this->lines()->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get();

        return [
            ...parent::toArray($request),
            'lines' => $lines->map(fn ($line) => new PayrollRunLineResource($line, $checker))->all(),
            'missing_employees' => $this->describeMissingEmployees($checker),
            'exclusions' => $this->describeExclusions(),
            'employees' => $this->describeSelectableEmployees(),
            'adjustments' => PayrollAdjustmentResource::collection($this->listAdjustments()),
            'posting' => $this->describePosting(),
            'payments' => PayrollPaymentResource::collection($this->payments()->with(['bankAccount', 'recorder'])->get()),
        ];
    }

    /** @return array{state: string, reason: string|null, reason_message: string|null}|null */
    private function describePosting(): ?array
    {
        if (in_array($this->status, PayrollRun::POSTED_STATUSES, true)) {
            return ['state' => self::POSTING_STATE_POSTED, 'reason' => null, 'reason_message' => null];
        }

        if ($this->status !== PayrollRun::STATUS_APPROVED) {
            return null;
        }

        $eventKey = ['type' => UnpostedEventFinder::TYPE_PAYROLL_RUN, 'id' => $this->id, 'date' => $this->pay_date->toDateString()];
        $reason = (new UnpostedEventFinder)->resolvePendingReason($eventKey, $this->resource->loadMissing('lines.items'));

        return ['state' => self::POSTING_STATE_PENDING, 'reason' => $reason, 'reason_message' => UnpostedEventFinder::REASON_MESSAGES[$reason]];
    }

    /** @return list<array<string, mixed>> */
    private function describeMissingEmployees(PayrollVarianceChecker $checker): array
    {
        return array_map(
            fn (array $missing) => ['employee' => new TimekeepingEmployeeResource($missing['employee']), 'previous_net_pay' => $missing['previous_net_pay']],
            $checker->listMissingEmployees(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function describeExclusions(): array
    {
        return $this->members()
            ->where('is_excluded', true)
            ->with(['employee.department', 'excluder'])
            ->orderBy('id')
            ->get()
            ->map(fn (PayrollRunMember $member) => [
                'id' => $member->id,
                'employee' => new TimekeepingEmployeeResource($member->employee),
                'reason' => $member->exclusion_reason,
                'created_by' => self::describePerson($member->excluder),
            ])
            ->all();
    }

    // the people an adjustment or an exclusion can still be made for: none once the run is closed
    /** @return list<TimekeepingEmployeeResource> */
    private function describeSelectableEmployees(): array
    {
        if (! $this->isEditable()) {
            return [];
        }

        $employeeIds = (new PayrollRunBuilder($this->resource))->listEmployeeIds();

        return Employee::with('department')
            ->whereIn('id', $employeeIds)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get()
            ->map(fn (Employee $employee) => new TimekeepingEmployeeResource($employee))
            ->all();
    }

    /** @return Collection<int, PayrollRunAdjustment> */
    private function listAdjustments(): Collection
    {
        return $this->adjustments()->with(['employee.department', 'payItemType', 'creator', 'updater'])->orderBy('id')->get();
    }
}
