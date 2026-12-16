<?php

namespace App\Http\Resources;

use App\Models\Employee;
use App\Models\PayrollRunAdjustment;
use App\Models\PayrollRunMember;
use App\Support\PayrollRunBuilder;
use App\Support\PayrollVarianceChecker;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** The run header plus its review table; the lines, exclusions and adjustments are read here. */
class PayrollRunDetailResource extends PayrollRunResource
{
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
        ];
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
