<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\DecideTimeCorrectionRequest;
use App\Http\Requests\ListTimeCorrectionsRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreOwnTimeCorrectionRequest;
use App\Http\Requests\StoreTimeCorrectionRequest;
use App\Http\Resources\TimeCorrectionDetailResource;
use App\Http\Resources\TimeCorrectionResource;
use App\Models\Employee;
use App\Models\TimeCorrection;
use App\Models\TimeCorrectionEvent;
use App\Notifications\RequestDecidedNotification;
use App\Support\DailyRecordBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class TimeCorrectionController extends Controller
{
    use SearchesPaginatedLists;

    public const NOT_PENDING_MESSAGE = 'Only a pending request can be approved or rejected.';

    public const LIST_RELATIONS = ['employee.department.head', 'requestedBy', 'decidedBy'];

    private const DETAIL_RELATIONS = [...self::LIST_RELATIONS, 'events.user'];

    private const TIME_LENGTH = 5;

    private const ACTION_BY_STATUS = [
        TimeCorrection::STATUS_PENDING => TimeCorrectionEvent::ACTION_CREATE,
        TimeCorrection::STATUS_APPROVED => TimeCorrectionEvent::ACTION_APPROVE,
        TimeCorrection::STATUS_REJECTED => TimeCorrectionEvent::ACTION_REJECT,
    ];

    public function listCorrections(ListTimeCorrectionsRequest $request): JsonResponse
    {
        $correctionPage = TimeCorrection::with(self::LIST_RELATIONS)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->when($request->filled('employee_id'), fn ($query) => $query->where('employee_id', $request->validated('employee_id')))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDate('date', '>=', $request->validated('date_from')))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDate('date', '<=', $request->validated('date_to')))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'time_corrections' => TimeCorrectionResource::collection($correctionPage->getCollection()),
            'meta' => $this->buildPageMeta($correctionPage),
        ]);
    }

    public function showCorrection(int $id): JsonResponse
    {
        return $this->buildDetailResponse(TimeCorrection::with(self::DETAIL_RELATIONS)->findOrFail($id));
    }

    public function createCorrection(StoreTimeCorrectionRequest $request): JsonResponse
    {
        $correction = DB::transaction(fn () => $this->createWithinLock($request), TimeCorrection::TRANSACTION_ATTEMPTS);

        if ($correction === null) {
            return $this->buildRefusal(Employee::TIMEKEEPING_LOCKED_MESSAGE);
        }

        return $this->buildDetailResponse($correction->load(self::DETAIL_RELATIONS), Response::HTTP_CREATED);
    }

    public function listOwnCorrections(SelfServiceRequest $request): JsonResponse
    {
        $correctionPage = TimeCorrection::with(self::LIST_RELATIONS)
            ->where('employee_id', $request->findOwnEmployee()->id)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'time_corrections' => TimeCorrectionResource::collection($correctionPage->getCollection()),
            'meta' => $this->buildPageMeta($correctionPage),
        ]);
    }

    public function createOwnCorrection(StoreOwnTimeCorrectionRequest $request): JsonResponse
    {
        return $this->createCorrection($request);
    }

    public function approveCorrection(DecideTimeCorrectionRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, TimeCorrection::STATUS_APPROVED);
    }

    public function rejectCorrection(DecideTimeCorrectionRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, TimeCorrection::STATUS_REJECTED);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function createWithinLock(StoreTimeCorrectionRequest $request): ?TimeCorrection
    {
        $employee = Employee::lockForUpdate()->findOrFail($request->validated('employee_id'));

        if ($employee->isTimekeepingLockedOn(CarbonImmutable::parse($request->validated('date')))) {
            return null;
        }

        $this->rejectPendingDuplicate($employee, $request->validated('date'));
        $correction = $employee->timeCorrections()->make($request->buildCorrectionAttributes());
        $correction->forceFill(['requested_by_user_id' => $request->user()->id])->save();
        $this->recordEvent($correction, [
            'time_in' => $request->validated('time_in'),
            'time_out' => $request->validated('time_out'),
        ]);

        return $correction;
    }

    private function decide(DecideTimeCorrectionRequest $request, string $toStatus): JsonResponse
    {
        // read before the transaction opens: the lock below must be its first statement, or the snapshot predates the wait
        $employeeId = TimeCorrection::findOrFail($request->route('id'))->employee_id;
        $decided = DB::transaction(function () use ($request, $toStatus, $employeeId) {
            Employee::lockForUpdate()->findOrFail($employeeId);

            return $this->decideWithinLock($request, $toStatus);
        }, TimeCorrection::TRANSACTION_ATTEMPTS);

        $decided instanceof JsonResponse || RequestDecidedNotification::notifySubject($decided);

        return $decided instanceof JsonResponse ? $decided : $this->buildDetailResponse($decided->load(self::DETAIL_RELATIONS));
    }

    // the employee is already locked by decide(); then the correction row, then the pay periods read by the lock check
    private function decideWithinLock(DecideTimeCorrectionRequest $request, string $toStatus): TimeCorrection|JsonResponse
    {
        $correction = TimeCorrection::with('employee')->lockForUpdate()->findOrFail($request->route('id'));
        $employee = $correction->employee;

        if (! $correction->isPending()) {
            return $this->buildRefusal(self::NOT_PENDING_MESSAGE);
        }

        $dateKey = $correction->date->toDateString();

        if ($employee->isTimekeepingLockedOn($correction->date->toImmutable())) {
            return $this->buildRefusal(Employee::TIMEKEEPING_LOCKED_MESSAGE);
        }

        // derived first, so `before` reflects the current taps and earlier approvals, never a stale or missing stored row
        $beforeRecord = (new DailyRecordBuilder([$employee], $correction->date->toImmutable(), $correction->date->toImmutable()))->build()->get($employee->id)?->get($dateKey);
        $correction->forceFill(['status' => $toStatus, 'decided_by_user_id' => $request->user()->id, 'decided_at' => now()])->save();
        $this->recordEvent($correction, [
            'before' => $beforeRecord === null ? null : ['first_in' => $beforeRecord->first_in, 'last_out' => $beforeRecord->last_out],
            'after' => ['time_in' => $this->formatTime($correction->time_in), 'time_out' => $this->formatTime($correction->time_out)],
        ]);

        return $correction;
    }

    private function rejectPendingDuplicate(Employee $employee, string $date): void
    {
        $hasPending = $employee->timeCorrections()->whereDate('date', $date)->where('status', TimeCorrection::STATUS_PENDING)->exists();

        if ($hasPending) {
            throw ValidationException::withMessages(['date' => StoreTimeCorrectionRequest::PENDING_EXISTS_MESSAGE]);
        }
    }

    // the event's action follows the status the request just reached; a pending request has only been created
    /** @param array<string, mixed> $payload */
    private function recordEvent(TimeCorrection $correction, array $payload): void
    {
        $isCreate = $correction->isPending();
        $correction->events()->create([
            'user_id' => auth()->id(),
            'action' => self::ACTION_BY_STATUS[$correction->status],
            'from_status' => $isCreate ? null : TimeCorrection::STATUS_PENDING,
            'to_status' => $correction->status,
            'payload' => $payload,
        ]);
    }

    private function formatTime(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, self::TIME_LENGTH);
    }

    private function buildDetailResponse(TimeCorrection $correction, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['time_correction' => TimeCorrectionDetailResource::make($correction)], $status);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
