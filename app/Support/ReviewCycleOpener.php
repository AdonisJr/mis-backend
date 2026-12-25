<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Models\ReviewTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviewCycleOpener
{
    private const INSERT_CHUNK_SIZE = 500;

    private const NAMED_EMPLOYEE_LIMIT = 5;

    private const EMPLOYEE_NAME_FORMAT = '%s %s, %s';

    public function __construct(private readonly int $cycleId) {}

    /** @return array{0: ReviewCycle, 1: int} the opened cycle and the number of reviews generated */
    public function open(): array
    {
        return DB::transaction(function () {
            $cycle = $this->lockDraftCycle();
            $assignments = $cycle->assignments()->get();
            $this->rejectInactiveTemplates($this->lockMappedTemplates($assignments));
            $employees = $this->listInScopeEmployees();
            $reviewRows = $this->buildReviewRows($cycle, $employees, $assignments);

            $this->insertReviews($reviewRows);
            $cycle->forceFill(['status' => ReviewCycle::STATUS_OPEN, 'opened_at' => now()])->save();

            return [$cycle, count($reviewRows)];
        }, Employee::TRANSACTION_ATTEMPTS);
    }

    private function lockDraftCycle(): ReviewCycle
    {
        $cycle = ReviewCycle::lockForUpdate()->findOrFail($this->cycleId);

        if (! $cycle->isDraft()) {
            throw ValidationException::withMessages(['review_cycle' => ReviewCycle::NOT_DRAFT_MESSAGE]);
        }

        return $cycle;
    }

    /** @return Collection<int, ReviewTemplate> */
    private function lockMappedTemplates(Collection $assignments): Collection
    {
        return ReviewTemplate::whereIn('id', $assignments->pluck('review_template_id')->unique())->orderBy('id')->lockForUpdate()->get();
    }

    /** @param Collection<int, ReviewTemplate> $templates */
    private function rejectInactiveTemplates(Collection $templates): void
    {
        $inactiveTemplate = $templates->firstWhere('is_active', false);

        if ($inactiveTemplate !== null) {
            throw ValidationException::withMessages(['review_cycle' => sprintf(ReviewCycle::INACTIVE_TEMPLATE_MESSAGE, $inactiveTemplate->name)]);
        }
    }

    /** @return Collection<int, Employee> */
    private function listInScopeEmployees(): Collection
    {
        return Employee::active()->with('department.head')->orderBy('id')->get();
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return list<array<string, mixed>>
     */
    private function buildReviewRows(ReviewCycle $cycle, Collection $employees, Collection $assignments): array
    {
        $reviewRows = [];
        $unmappedEmployees = [];
        $createdAt = now();

        foreach ($employees as $employee) {
            $templateId = $this->findTemplateId($employee, $assignments);

            if ($templateId === null) {
                $unmappedEmployees[] = $employee;

                continue;
            }

            $reviewRows[] = [
                'review_cycle_id' => $cycle->id,
                'employee_id' => $employee->id,
                'review_template_id' => $templateId,
                'reviewer_employee_id' => $this->findDefaultReviewerId($employee),
                'status' => PerformanceReview::STATUS_NOT_STARTED,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];
        }

        $this->rejectUnmappedEmployees($unmappedEmployees);

        return $reviewRows;
    }

    // the exact (position, employment type) row beats the position-only row
    private function findTemplateId(Employee $employee, Collection $assignments): ?int
    {
        if ($employee->position_id === null) {
            return null;
        }

        $positionAssignments = $assignments->where('position_id', $employee->position_id);
        $assignment = $positionAssignments->firstWhere('employment_type', $employee->employment_type)
            ?? $positionAssignments->firstWhere('employment_type', null);

        return $assignment?->review_template_id;
    }

    private function findDefaultReviewerId(Employee $employee): ?int
    {
        $head = $employee->department?->head;

        if ($head === null || $head->isSeparated() || $head->id === $employee->id) {
            return null;
        }

        return $head->id;
    }

    /** @param list<Employee> $unmappedEmployees */
    private function rejectUnmappedEmployees(array $unmappedEmployees): void
    {
        if ($unmappedEmployees === []) {
            return;
        }

        $sortedEmployees = collect($unmappedEmployees)->sortBy([['last_name', 'asc'], ['first_name', 'asc'], ['id', 'asc']])->values();
        $namedEmployees = $sortedEmployees->take(self::NAMED_EMPLOYEE_LIMIT)
            ->map(fn (Employee $employee) => sprintf(self::EMPLOYEE_NAME_FORMAT, $employee->employee_no, $employee->last_name, $employee->first_name))
            ->implode('; ');
        $hiddenCount = $sortedEmployees->count() - self::NAMED_EMPLOYEE_LIMIT;
        $nameList = $hiddenCount > 0 ? $namedEmployees.'; and '.$hiddenCount.' more' : $namedEmployees;

        throw ValidationException::withMessages([
            'review_cycle' => sprintf(ReviewCycle::UNMAPPED_MESSAGE, $sortedEmployees->count(), $nameList),
        ]);
    }

    /** @param list<array<string, mixed>> $reviewRows */
    private function insertReviews(array $reviewRows): void
    {
        foreach (array_chunk($reviewRows, self::INSERT_CHUNK_SIZE) as $reviewChunk) {
            PerformanceReview::insert($reviewChunk);
        }
    }
}
