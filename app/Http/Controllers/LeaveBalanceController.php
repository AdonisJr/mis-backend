<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListLeaveBalancesRequest;
use App\Http\Requests\ShowEmployeeLeaveBalancesRequest;
use App\Http\Requests\ShowOwnLeaveBalancesRequest;
use App\Http\Resources\LeaveBalanceDetailResource;
use App\Http\Resources\LeaveBalanceResource;
use App\Http\Resources\TimekeepingEmployeeResource;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Support\LeaveBalanceCheck;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

class LeaveBalanceController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['employee_no', 'last_name', 'first_name'];

    private const NO_PENDING_DAYS = '0.00';

    public function listBalances(ListLeaveBalancesRequest $request): JsonResponse
    {
        $year = $request->resolveYear();
        $employeeQuery = Employee::with('department')
            ->where(fn ($query) => $query->active()->orWhereHas('leaveBalances', fn ($balanceQuery) => $balanceQuery->where('year', $year)))
            ->when($request->filled('employee_id'), fn ($query) => $query->where('employees.id', $request->validated('employee_id')))
            ->when($request->filled('department_id'), fn ($query) => $query->where('department_id', $request->validated('department_id')))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');
        $this->applySearch($employeeQuery, (string) $request->validated('search'));
        $employeePage = $employeeQuery->paginate();
        $employeeIds = $employeePage->getCollection()->pluck('id')->all();
        $balanceQuery = $this->buildBalanceQuery($year)
            ->whereIn('employee_id', $employeeIds)
            ->when($request->filled('leave_type_id'), fn ($query) => $query->where('leave_type_id', $request->validated('leave_type_id')));
        $balancesByEmployee = $this->sortByTypeCode($balanceQuery->get())->groupBy('employee_id');
        $pendingDays = LeaveBalanceCheck::indexPendingDays($employeeIds);

        return response()->json([
            'year' => $year,
            'employees' => $employeePage->getCollection()->map(fn (Employee $employee) => [
                'employee' => TimekeepingEmployeeResource::make($employee),
                'balances' => $this->buildBalanceResources($balancesByEmployee->get($employee->id, collect()), $pendingDays),
            ])->values(),
            'meta' => $this->buildPageMeta($employeePage),
        ]);
    }

    public function listEmployeeBalances(ShowEmployeeLeaveBalancesRequest $request, int $id): JsonResponse
    {
        $employee = Employee::with('department')->findOrFail($id);
        $year = $request->resolveYear();

        return response()->json([
            'employee' => TimekeepingEmployeeResource::make($employee),
            'year' => $year,
            'balances' => $this->buildBalanceResources($this->sortByTypeCode($this->buildBalanceQuery($year)->where('employee_id', $id)->get()), LeaveBalanceCheck::indexPendingDays([$id])),
        ]);
    }

    public function listOwnBalances(ShowOwnLeaveBalancesRequest $request): JsonResponse
    {
        return $this->listEmployeeBalances($request, $request->findOwnEmployee()->id);
    }

    public function showBalance(int $id): JsonResponse
    {
        $balance = LeaveBalance::with(['employee.department', 'leaveType', 'entries.user'])->findOrFail($id);
        $pendingDays = LeaveBalanceCheck::indexPendingDays([$balance->employee_id]);

        return response()->json([
            'leave_balance' => LeaveBalanceDetailResource::make($balance)->includePending($this->findPendingDays($balance, $pendingDays)),
        ]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    /** @return Builder<LeaveBalance> */
    private function buildBalanceQuery(int $year): Builder
    {
        return LeaveBalance::with('leaveType')->where('year', $year);
    }

    /**
     * @param  Collection<int, LeaveBalance>  $balances
     * @return Collection<int, LeaveBalance> in leave type code order
     */
    private function sortByTypeCode(Collection $balances): Collection
    {
        return $balances->sortBy(fn (LeaveBalance $balance) => $balance->leaveType->code)->values();
    }

    /**
     * @param  iterable<LeaveBalance>  $balances
     * @param  array<int, array<int, array<int, string>>>  $pendingDays
     * @return list<LeaveBalanceResource>
     */
    private function buildBalanceResources(iterable $balances, array $pendingDays): array
    {
        $resources = [];

        foreach ($balances as $balance) {
            $resources[] = LeaveBalanceResource::make($balance)->includePending($this->findPendingDays($balance, $pendingDays));
        }

        return $resources;
    }

    /** @param array<int, array<int, array<int, string>>> $pendingDays */
    private function findPendingDays(LeaveBalance $balance, array $pendingDays): string
    {
        return $pendingDays[$balance->employee_id][$balance->leave_type_id][$balance->year] ?? self::NO_PENDING_DAYS;
    }
}
