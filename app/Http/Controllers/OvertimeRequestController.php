<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\DecideOvertimeRequestRequest;
use App\Http\Requests\ListOvertimeRequestsRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreOvertimeRequestRequest;
use App\Http\Requests\StoreOwnOvertimeRequestRequest;
use App\Http\Resources\OvertimeRequestDetailResource;
use App\Http\Resources\OvertimeRequestResource;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\OvertimeRequestEvent;
use App\Notifications\RequestDecidedNotification;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class OvertimeRequestController extends Controller
{
    use SearchesPaginatedLists;

    public const LIST_RELATIONS = ['employee.department.head', 'requestedBy', 'decidedBy'];

    private const DETAIL_RELATIONS = [...self::LIST_RELATIONS, 'events.user'];

    private const ACTION_BY_STATUS = [
        OvertimeRequest::STATUS_PENDING => OvertimeRequestEvent::ACTION_CREATE,
        OvertimeRequest::STATUS_APPROVED => OvertimeRequestEvent::ACTION_APPROVE,
        OvertimeRequest::STATUS_REJECTED => OvertimeRequestEvent::ACTION_REJECT,
    ];

    public function listRequests(ListOvertimeRequestsRequest $request): JsonResponse
    {
        $requestPage = OvertimeRequest::with(self::LIST_RELATIONS)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->when($request->filled('employee_id'), fn ($query) => $query->where('employee_id', $request->validated('employee_id')))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDate('date', '>=', $request->validated('date_from')))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDate('date', '<=', $request->validated('date_to')))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'overtime_requests' => OvertimeRequestResource::collection($requestPage->getCollection()),
            'meta' => $this->buildPageMeta($requestPage),
        ]);
    }

    public function showRequest(int $id): JsonResponse
    {
        return $this->buildDetailResponse(OvertimeRequest::with(self::DETAIL_RELATIONS)->findOrFail($id));
    }

    public function createRequest(StoreOvertimeRequestRequest $request): JsonResponse
    {
        $overtimeRequest = DB::transaction(fn () => $this->createWithinLock($request), OvertimeRequest::TRANSACTION_ATTEMPTS);

        if ($overtimeRequest === null) {
            return $this->buildRefusal(Employee::TIMEKEEPING_LOCKED_MESSAGE);
        }

        return $this->buildDetailResponse($overtimeRequest->load(self::DETAIL_RELATIONS), Response::HTTP_CREATED);
    }

    public function listOwnRequests(SelfServiceRequest $request): JsonResponse
    {
        $requestPage = OvertimeRequest::with(self::LIST_RELATIONS)
            ->where('employee_id', $request->findOwnEmployee()->id)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'overtime_requests' => OvertimeRequestResource::collection($requestPage->getCollection()),
            'meta' => $this->buildPageMeta($requestPage),
        ]);
    }

    public function createOwnRequest(StoreOwnOvertimeRequestRequest $request): JsonResponse
    {
        return $this->createRequest($request);
    }

    public function approveRequest(DecideOvertimeRequestRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, OvertimeRequest::STATUS_APPROVED);
    }

    public function rejectRequest(DecideOvertimeRequestRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, OvertimeRequest::STATUS_REJECTED);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function createWithinLock(StoreOvertimeRequestRequest $request): ?OvertimeRequest
    {
        $employee = Employee::lockForUpdate()->findOrFail($request->validated('employee_id'));

        if ($employee->isTimekeepingLockedOn(CarbonImmutable::parse($request->validated('date')))) {
            return null;
        }

        $overtimeRequest = $employee->overtimeRequests()->make($request->safe()->only(['date', 'hours', 'reason']));
        $overtimeRequest->forceFill(['requested_by_user_id' => $request->user()->id])->save();
        $this->recordEvent($overtimeRequest);

        return $overtimeRequest;
    }

    private function decide(DecideOvertimeRequestRequest $request, string $toStatus): JsonResponse
    {
        // read before the transaction opens: the lock below must be its first statement, or the snapshot predates the wait
        $employeeId = OvertimeRequest::findOrFail($request->route('id'))->employee_id;
        $decided = DB::transaction(function () use ($request, $toStatus, $employeeId) {
            Employee::lockForUpdate()->findOrFail($employeeId);

            return $this->decideWithinLock($request, $toStatus);
        }, OvertimeRequest::TRANSACTION_ATTEMPTS);

        $decided instanceof JsonResponse || RequestDecidedNotification::notifySubject($decided);

        return $decided instanceof JsonResponse ? $decided : $this->buildDetailResponse($decided->load(self::DETAIL_RELATIONS));
    }

    // the employee is already locked by decide(); then the request row, then the pay periods read by the lock check
    private function decideWithinLock(DecideOvertimeRequestRequest $request, string $toStatus): OvertimeRequest|JsonResponse
    {
        $overtimeRequest = OvertimeRequest::with('employee')->lockForUpdate()->findOrFail($request->route('id'));
        $employee = $overtimeRequest->employee;

        if (! $overtimeRequest->isPending()) {
            return $this->buildRefusal(TimeCorrectionController::NOT_PENDING_MESSAGE);
        }

        if ($employee->isTimekeepingLockedOn($overtimeRequest->date->toImmutable())) {
            return $this->buildRefusal(Employee::TIMEKEEPING_LOCKED_MESSAGE);
        }

        $overtimeRequest->forceFill(['status' => $toStatus, 'decided_by_user_id' => $request->user()->id, 'decided_at' => now()])->save();
        $this->recordEvent($overtimeRequest);

        return $overtimeRequest;
    }

    // the event's action follows the status the request just reached; a pending request has only been created
    private function recordEvent(OvertimeRequest $overtimeRequest): void
    {
        $isCreate = $overtimeRequest->isPending();
        $overtimeRequest->events()->create([
            'user_id' => auth()->id(),
            'action' => self::ACTION_BY_STATUS[$overtimeRequest->status],
            'from_status' => $isCreate ? null : OvertimeRequest::STATUS_PENDING,
            'to_status' => $overtimeRequest->status,
            'payload' => ['hours' => $overtimeRequest->hours],
        ]);
    }

    private function buildDetailResponse(OvertimeRequest $overtimeRequest, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['overtime_request' => OvertimeRequestDetailResource::make($overtimeRequest)], $status);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
