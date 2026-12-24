<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\DecideEmployeeChangeRequestRequest;
use App\Http\Requests\ListEmployeeChangeRequestsRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreEmployeeChangeRequestRequest;
use App\Http\Resources\EmployeeChangeRequestDetailResource;
use App\Http\Resources\EmployeeChangeRequestResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeChangeRequest;
use App\Models\EmployeeChangeRequestEvent;
use App\Notifications\RequestDecidedNotification;
use App\Support\EmployeeAuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EmployeeChangeRequestController extends Controller
{
    use SearchesPaginatedLists;

    private const LIST_RELATIONS = ['employee.department', 'requestedBy', 'decidedBy'];

    private const DETAIL_RELATIONS = [...self::LIST_RELATIONS, 'events.user'];

    private const ACTION_BY_STATUS = [
        EmployeeChangeRequest::STATUS_PENDING => EmployeeChangeRequestEvent::ACTION_CREATE,
        EmployeeChangeRequest::STATUS_APPROVED => EmployeeChangeRequestEvent::ACTION_APPROVE,
        EmployeeChangeRequest::STATUS_REJECTED => EmployeeChangeRequestEvent::ACTION_REJECT,
        EmployeeChangeRequest::STATUS_CANCELLED => EmployeeChangeRequestEvent::ACTION_CANCEL,
    ];

    private const AUDIT_ACTION_BY_STATUS = [
        EmployeeChangeRequest::STATUS_PENDING => EmployeeAuditLog::ACTION_CHANGE_REQUEST_FILED,
        EmployeeChangeRequest::STATUS_APPROVED => EmployeeAuditLog::ACTION_CHANGE_REQUEST_APPROVED,
        EmployeeChangeRequest::STATUS_REJECTED => EmployeeAuditLog::ACTION_CHANGE_REQUEST_REJECTED,
        EmployeeChangeRequest::STATUS_CANCELLED => EmployeeAuditLog::ACTION_CHANGE_REQUEST_CANCELLED,
    ];

    public function listOwnRequests(SelfServiceRequest $request): JsonResponse
    {
        return $this->buildListResponse(EmployeeChangeRequest::where('employee_id', $request->findOwnEmployee()->id));
    }

    public function listRequests(ListEmployeeChangeRequestsRequest $request): JsonResponse
    {
        $listQuery = EmployeeChangeRequest::query()
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->when($request->filled('employee_id'), fn ($query) => $query->where('employee_id', $request->validated('employee_id')));

        return $this->buildListResponse($listQuery);
    }

    public function showRequest(int $id): JsonResponse
    {
        return $this->buildDetailResponse(EmployeeChangeRequest::with(self::DETAIL_RELATIONS)->findOrFail($id));
    }

    public function createRequest(StoreEmployeeChangeRequestRequest $request): JsonResponse
    {
        $changeRequest = DB::transaction(fn () => $this->createWithinLock($request), EmployeeChangeRequest::TRANSACTION_ATTEMPTS);

        return $this->buildDetailResponse($changeRequest->load(self::DETAIL_RELATIONS), Response::HTTP_CREATED);
    }

    public function cancelOwnRequest(SelfServiceRequest $request, int $id): JsonResponse
    {
        // another employee's row answers 404, never 403
        $employeeId = $request->findOwnEmployee()->id;
        EmployeeChangeRequest::where('employee_id', $employeeId)->findOrFail($id);
        $cancelled = DB::transaction(fn () => $this->cancelWithinLock($request, $id), EmployeeChangeRequest::TRANSACTION_ATTEMPTS);

        return $cancelled instanceof JsonResponse ? $cancelled : $this->buildDetailResponse($cancelled->load(self::DETAIL_RELATIONS));
    }

    public function approveRequest(DecideEmployeeChangeRequestRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, EmployeeChangeRequest::STATUS_APPROVED);
    }

    public function rejectRequest(DecideEmployeeChangeRequestRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, EmployeeChangeRequest::STATUS_REJECTED);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    /** @param Builder<EmployeeChangeRequest> $listQuery */
    private function buildListResponse(Builder $listQuery): JsonResponse
    {
        $requestPage = $listQuery->with(self::LIST_RELATIONS)->orderByDesc('created_at')->orderByDesc('id')->paginate();

        return response()->json([
            'change_requests' => EmployeeChangeRequestResource::collection($requestPage->getCollection()),
            'meta' => $this->buildPageMeta($requestPage),
        ]);
    }

    // the employee lock serialises two filings; the pending check runs again because the validation read it unlocked
    private function createWithinLock(StoreEmployeeChangeRequestRequest $request): EmployeeChangeRequest
    {
        $employee = Employee::lockForUpdate()->findOrFail($request->findOwnEmployee()->id);
        $hasPending = $employee->changeRequests()->where('status', EmployeeChangeRequest::STATUS_PENDING)->exists();

        if ($hasPending) {
            throw ValidationException::withMessages(['requested_values' => EmployeeChangeRequest::PENDING_EXISTS_MESSAGE]);
        }

        $changeRequest = $employee->changeRequests()->make(['requested_values' => $request->listChangedValues(), 'reason' => $request->validated('reason')]);
        $changeRequest->forceFill(['requested_by_user_id' => $request->user()->id])->save();
        $changeRequest->setRelation('employee', $employee);
        $this->recordTransition($request, $changeRequest);

        return $changeRequest;
    }

    // lock order: employee, then the request row, as in decide(), so a cancel racing an approval cannot deadlock
    private function cancelWithinLock(SelfServiceRequest $request, int $id): EmployeeChangeRequest|JsonResponse
    {
        $employee = Employee::lockForUpdate()->findOrFail($request->findOwnEmployee()->id);
        $changeRequest = EmployeeChangeRequest::lockForUpdate()->findOrFail($id);

        if (! $changeRequest->isPending()) {
            return $this->buildRefusal(EmployeeChangeRequest::NOT_CANCELLABLE_MESSAGE);
        }

        $changeRequest->forceFill(['status' => EmployeeChangeRequest::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        $this->recordTransition($request, $changeRequest->setRelation('employee', $employee));

        return $changeRequest;
    }

    private function decide(DecideEmployeeChangeRequestRequest $request, string $toStatus): JsonResponse
    {
        // read before the transaction opens: the employee lock must be its first statement
        $employeeId = EmployeeChangeRequest::findOrFail($request->route('id'))->employee_id;
        $decided = DB::transaction(function () use ($request, $toStatus, $employeeId) {
            $employee = Employee::lockForUpdate()->findOrFail($employeeId);

            return $this->decideWithinLock($request, $toStatus, $employee);
        }, EmployeeChangeRequest::TRANSACTION_ATTEMPTS);

        if ($decided instanceof JsonResponse) {
            return $decided;
        }

        RequestDecidedNotification::notifySubject($decided);

        return $this->buildDetailResponse($decided->load(self::DETAIL_RELATIONS));
    }

    private function decideWithinLock(DecideEmployeeChangeRequestRequest $request, string $toStatus, Employee $employee): EmployeeChangeRequest|JsonResponse
    {
        $changeRequest = EmployeeChangeRequest::lockForUpdate()->findOrFail($request->route('id'));

        if (! $changeRequest->isPending()) {
            return $this->buildRefusal(EmployeeChangeRequest::NOT_PENDING_MESSAGE);
        }

        $isApproval = $toStatus === EmployeeChangeRequest::STATUS_APPROVED;

        if ($isApproval && $employee->isSeparated()) {
            return $this->buildRefusal(HrEmployeeController::SEPARATED_EDIT_MESSAGE);
        }

        $isApproval && $employee->fill($changeRequest->requested_values)->save();
        $changeRequest->forceFill(['status' => $toStatus, 'decided_by_user_id' => $request->user()->id, 'decided_at' => now()])->save();
        $this->recordTransition($request, $changeRequest->setRelation('employee', $employee));

        return $changeRequest;
    }

    // the event and the audit row follow the status the request just reached
    private function recordTransition(Request $request, EmployeeChangeRequest $changeRequest): void
    {
        $isCreate = $changeRequest->isPending();
        $changeRequest->events()->create([
            'user_id' => $request->user()->id,
            'action' => self::ACTION_BY_STATUS[$changeRequest->status],
            'from_status' => $isCreate ? null : EmployeeChangeRequest::STATUS_PENDING,
            'to_status' => $changeRequest->status,
            'payload' => ['fields' => $changeRequest->listRequestedFields()],
        ]);
        (new EmployeeAuditTrail($request, $changeRequest->employee))->record(self::AUDIT_ACTION_BY_STATUS[$changeRequest->status], $changeRequest->listRequestedFields());
    }

    private function buildDetailResponse(EmployeeChangeRequest $changeRequest, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['change_request' => EmployeeChangeRequestDetailResource::make($changeRequest)], $status);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
