<?php

namespace App\Support;

use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use Illuminate\Support\Facades\DB;

class ReviewCycleProgressBuilder
{
    public function __construct(private readonly ReviewCycle $cycle) {}

    /** @return list<array{department: array{id: int, name: string}|null, total: int, not_started: int, in_review: int, submitted: int, acknowledged: int}> */
    public function build(): array
    {
        $statusCounts = PerformanceReview::query()
            ->where('performance_reviews.review_cycle_id', $this->cycle->id)
            ->leftJoin('employees', 'employees.id', '=', 'performance_reviews.employee_id')
            ->leftJoin('departments', 'departments.id', '=', 'employees.department_id')
            ->groupBy('departments.id', 'departments.name', 'performance_reviews.status')
            ->select('departments.id as department_id', 'departments.name as department_name', 'performance_reviews.status as review_status', DB::raw('COUNT(*) as review_count'))
            ->toBase()
            ->get();

        return $this->sortRows($this->foldRows($statusCounts));
    }

    /** @return array<string, array<string, mixed>> */
    private function foldRows(iterable $statusCounts): array
    {
        $progressRows = [];

        foreach ($statusCounts as $statusCount) {
            $rowKey = (string) $statusCount->department_id;
            $progressRows[$rowKey] ??= [
                'department' => $statusCount->department_id === null ? null : ['id' => (int) $statusCount->department_id, 'name' => $statusCount->department_name],
                'total' => 0,
                ...array_fill_keys(PerformanceReview::STATUSES, 0),
            ];
            $progressRows[$rowKey][$statusCount->review_status] = (int) $statusCount->review_count;
            $progressRows[$rowKey]['total'] += (int) $statusCount->review_count;
        }

        return $progressRows;
    }

    /**
     * @param  array<string, array<string, mixed>>  $progressRows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $progressRows): array
    {
        $sortedRows = array_values($progressRows);
        usort($sortedRows, fn (array $left, array $right) => [$left['department'] === null, $left['department']['name'] ?? '']
            <=> [$right['department'] === null, $right['department']['name'] ?? '']);

        return $sortedRows;
    }
}
