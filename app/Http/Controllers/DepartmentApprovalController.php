<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListDepartmentApprovalsRequest;
use App\Http\Resources\LeaveRequestResource;
use App\Http\Resources\OvertimeRequestResource;
use App\Http\Resources\TimeCorrectionResource;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\TimeCorrection;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/** The pending queues of the caller's own department; deciding reuses the existing approve and reject routes. */
class DepartmentApprovalController extends Controller
{
    use SearchesPaginatedLists;

    public function listLeaveRequests(ListDepartmentApprovalsRequest $request): JsonResponse
    {
        $queuePage = $this->paginateQueue(LeaveRequest::with(LeaveRequestController::LIST_RELATIONS), $request);

        return response()->json([
            'leave_requests' => LeaveRequestResource::collection($queuePage->getCollection()),
            'meta' => $this->buildPageMeta($queuePage),
        ]);
    }

    public function listTimeCorrections(ListDepartmentApprovalsRequest $request): JsonResponse
    {
        $queuePage = $this->paginateQueue(TimeCorrection::with(TimeCorrectionController::LIST_RELATIONS), $request);

        return response()->json([
            'time_corrections' => TimeCorrectionResource::collection($queuePage->getCollection()),
            'meta' => $this->buildPageMeta($queuePage),
        ]);
    }

    public function listOvertimeRequests(ListDepartmentApprovalsRequest $request): JsonResponse
    {
        $queuePage = $this->paginateQueue(OvertimeRequest::with(OvertimeRequestController::LIST_RELATIONS), $request);

        return response()->json([
            'overtime_requests' => OvertimeRequestResource::collection($queuePage->getCollection()),
            'meta' => $this->buildPageMeta($queuePage),
        ]);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    // the caller's own record and the rows the caller entered are left out, so every row shown can be decided
    private function paginateQueue(Builder $queueQuery, ListDepartmentApprovalsRequest $request): LengthAwarePaginator
    {
        $ownEmployeeId = $request->findOwnEmployee()->id;

        return $queueQuery
            ->where('status', TimeCorrection::STATUS_PENDING)
            ->where('requested_by_user_id', '!=', $request->user()->id)
            ->whereHas('employee', fn (Builder $employeeQuery) => $employeeQuery
                ->whereKeyNot($ownEmployeeId)
                ->whereHas('department', fn (Builder $departmentQuery) => $departmentQuery->where('head_employee_id', $ownEmployeeId)))
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate();
    }
}
