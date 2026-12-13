<?php

namespace App\Support;

use App\Models\LeaveRequest;
use Carbon\CarbonImmutable;

/** The approved leave of a date range, placed on each of the employee's working dates. */
class LeaveCalendarBuilder
{
    private const DATE_FORMAT = 'Y-m-d';

    /** @var array<string, list<LeaveRequest>> */
    private array $requestsByDate = [];

    public function __construct(
        private readonly CarbonImmutable $dateFrom,
        private readonly CarbonImmutable $dateTo,
        private readonly ?int $departmentId,
    ) {}

    /** @return list<array{date: string, entries: list<LeaveRequest>}> every date of the range, ascending */
    public function build(): array
    {
        $approvedRequests = LeaveRequest::with(['employee.department', 'leaveType'])
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $this->dateTo->toDateString())
            ->whereDate('end_date', '>=', $this->dateFrom->toDateString())
            ->when($this->departmentId !== null, fn ($query) => $query->whereHas('employee', fn ($employeeQuery) => $employeeQuery->where('department_id', $this->departmentId)))
            ->get();

        foreach ($approvedRequests as $approvedRequest) {
            $this->placeRequest($approvedRequest);
        }

        return $this->buildDays();
    }

    private function placeRequest(LeaveRequest $leaveRequest): void
    {
        $workingDates = (new LeaveDayCounter($leaveRequest->employee))->listWorkingDates(
            $leaveRequest->start_date->toImmutable()->max($this->dateFrom),
            $leaveRequest->end_date->toImmutable()->min($this->dateTo),
        );

        foreach ($workingDates as $workingDate) {
            $this->requestsByDate[$workingDate][] = $leaveRequest;
        }
    }

    /** @return list<array{date: string, entries: list<LeaveRequest>}> */
    private function buildDays(): array
    {
        $days = [];

        for ($date = $this->dateFrom; $date->lessThanOrEqualTo($this->dateTo); $date = $date->addDay()) {
            $dateKey = $date->format(self::DATE_FORMAT);
            $entries = collect($this->requestsByDate[$dateKey] ?? [])
                ->sortBy([['employee.last_name', 'asc'], ['employee.first_name', 'asc'], ['employee_id', 'asc']])
                ->values()
                ->all();
            $days[] = ['date' => $dateKey, 'entries' => $entries];
        }

        return $days;
    }
}
