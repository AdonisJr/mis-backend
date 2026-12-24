<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListLeaveRequestsRequest;
use App\Http\Requests\PreviewLeaveDayCountRequest;
use App\Http\Requests\PreviewOwnLeaveDayCountRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreLeaveRequestRequest;
use App\Http\Requests\StoreOwnLeaveRequestRequest;
use App\Http\Resources\LeaveRequestDetailResource;
use App\Http\Resources\LeaveRequestResource;
use App\Http\Resources\OwnLeaveRequestDetailResource;
use App\Http\Resources\OwnLeaveRequestResource;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestEvent;
use App\Support\LeaveDayCounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class LeaveRequestController extends Controller
{
    use SearchesPaginatedLists;

    public const LIST_RELATIONS = ['employee.department.head', 'leaveType', 'requestedBy', 'decidedBy', 'cancelledBy'];

    private const DETAIL_RELATIONS = [...self::LIST_RELATIONS, 'events.user'];

    public function listRequests(ListLeaveRequestsRequest $request): JsonResponse
    {
        $requestPage = LeaveRequest::with(self::LIST_RELATIONS)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->when($request->filled('employee_id'), fn ($query) => $query->where('employee_id', $request->validated('employee_id')))
            ->when($request->filled('leave_type_id'), fn ($query) => $query->where('leave_type_id', $request->validated('leave_type_id')))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDate('end_date', '>=', $request->validated('date_from')))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDate('start_date', '<=', $request->validated('date_to')))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'leave_requests' => LeaveRequestResource::collection($requestPage->getCollection()),
            'meta' => $this->buildPageMeta($requestPage),
        ]);
    }

    public function showRequest(int $id): JsonResponse
    {
        return $this->buildDetailResponse(LeaveRequest::with(self::DETAIL_RELATIONS)->findOrFail($id));
    }

    public function previewDayCount(PreviewLeaveDayCountRequest $request): JsonResponse
    {
        $workingDates = $request->findWorkingDates();
        $daysByYear = LeaveDayCounter::buildDaysByYear($workingDates, $request->validated('half_day_portion'));

        return response()->json([
            'days' => LeaveDayCounter::sumDays($daysByYear),
            'days_by_year' => (object) $daysByYear,
            'working_dates' => $workingDates,
        ]);
    }

    public function listOwnRequests(SelfServiceRequest $request): JsonResponse
    {
        $requestPage = LeaveRequest::with(self::LIST_RELATIONS)
            ->where('employee_id', $request->findOwnEmployee()->id)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'leave_requests' => OwnLeaveRequestResource::collection($requestPage->getCollection()),
            'meta' => $this->buildPageMeta($requestPage),
        ]);
    }

    public function previewOwnDayCount(PreviewOwnLeaveDayCountRequest $request): JsonResponse
    {
        return $this->previewDayCount($request);
    }

    public function createRequest(StoreLeaveRequestRequest $request): JsonResponse
    {
        $leaveRequest = $this->storeWithinTransaction($request);

        if ($leaveRequest instanceof JsonResponse) {
            return $leaveRequest;
        }

        return $this->buildDetailResponse($leaveRequest->load(self::DETAIL_RELATIONS), Response::HTTP_CREATED);
    }

    public function createOwnRequest(StoreOwnLeaveRequestRequest $request): JsonResponse
    {
        $leaveRequest = $this->storeWithinTransaction($request);

        if ($leaveRequest instanceof JsonResponse) {
            return $leaveRequest;
        }

        return response()->json(['leave_request' => OwnLeaveRequestDetailResource::make($leaveRequest->load(self::DETAIL_RELATIONS))], Response::HTTP_CREATED);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function storeWithinTransaction(StoreLeaveRequestRequest $request): LeaveRequest|JsonResponse
    {
        $leaveRequest = DB::transaction(fn () => $this->createWithinLock($request), LeaveRequest::TRANSACTION_ATTEMPTS);

        if ($leaveRequest === null) {
            return response()->json(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $leaveRequest;
    }

    // lock order: employee, then the new request; the re-checks run again because the validation read the rows unlocked
    private function createWithinLock(StoreLeaveRequestRequest $request): ?LeaveRequest
    {
        $employee = Employee::lockForUpdate()->findOrFail($request->validated('employee_id'));
        $draftRequest = $request->buildDraftRequest();

        if ($employee->isTimekeepingLockedBetween($draftRequest->start_date->toImmutable(), $draftRequest->end_date->toImmutable())) {
            return null;
        }

        $this->rejectStaleDraft($request);
        $draftRequest->forceFill(['requested_by_user_id' => $request->user()->id])->save();
        $draftRequest->events()->create([
            'user_id' => $request->user()->id,
            'action' => LeaveRequestEvent::ACTION_CREATE,
            'from_status' => null,
            'to_status' => $draftRequest->status,
            'payload' => ['days' => $draftRequest->days, 'days_by_year' => $draftRequest->days_by_year],
        ]);

        return $draftRequest;
    }

    private function rejectStaleDraft(StoreLeaveRequestRequest $request): void
    {
        $overlapMessage = $request->findOverlapMessage();

        if ($overlapMessage !== null) {
            throw ValidationException::withMessages(['start_date' => $overlapMessage]);
        }

        $shortfallMessage = $request->findShortfallMessage();

        if ($shortfallMessage !== null) {
            throw ValidationException::withMessages(['leave_type_id' => $shortfallMessage]);
        }
    }

    private function buildDetailResponse(LeaveRequest $leaveRequest, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['leave_request' => LeaveRequestDetailResource::make($leaveRequest)], $status);
    }
}
