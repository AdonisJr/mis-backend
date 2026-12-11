<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListHrCatalogRequest;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StorePayScheduleRequest;
use App\Http\Requests\UpdatePayScheduleRequest;
use App\Http\Resources\PayScheduleResource;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PayScheduleController extends Controller
{
    use SearchesPaginatedLists;

    public const USED_DELETE_MESSAGE = 'The pay schedule has employees or periods in payroll and cannot be deleted. Deactivate it instead.';

    public const RULES_LOCKED_MESSAGE = 'The pay rules of a schedule with generated periods cannot change. Create a new schedule instead.';

    public const DEFAULT_LOCKED_MESSAGE = 'The default pay schedule cannot be deactivated or deleted.';

    private const SEARCH_COLUMNS = ['name'];

    public function listSchedules(ListHrCatalogRequest $request): JsonResponse
    {
        $listQuery = PaySchedule::query()
            ->withExists([
                'employeeAssignments',
                'periods as '.PaySchedule::PERIODS_FLAG_ATTRIBUTE,
                'periods as '.PaySchedule::LOCKED_PERIOD_FLAG_ATTRIBUTE => fn ($query) => $query->where('status', '!=', PayPeriod::STATUS_OPEN),
            ])
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->orderBy('name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));

        return response()->json(['pay_schedules' => PayScheduleResource::collection($listQuery->get())]);
    }

    public function showSchedule(int $id): JsonResponse
    {
        return response()->json(['pay_schedule' => PayScheduleResource::make(PaySchedule::findOrFail($id))]);
    }

    public function createSchedule(StorePayScheduleRequest $request): JsonResponse
    {
        $schedule = DB::transaction(fn () => $this->createWithinLock($request), PaySchedule::TRANSACTION_ATTEMPTS);

        return response()->json(['pay_schedule' => PayScheduleResource::make($schedule)], Response::HTTP_CREATED);
    }

    public function updateSchedule(UpdatePayScheduleRequest $request, int $id): JsonResponse
    {
        PaySchedule::findOrFail($id);

        return DB::transaction(fn () => $this->updateWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    public function deactivateSchedule(int $id): JsonResponse
    {
        PaySchedule::findOrFail($id);

        return DB::transaction(fn () => $this->deactivateWithinLock($id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    public function reactivateSchedule(int $id): JsonResponse
    {
        $schedule = PaySchedule::findOrFail($id);
        $schedule->forceFill(['is_active' => true])->save();

        return response()->json(['pay_schedule' => PayScheduleResource::make($schedule)]);
    }

    public function deleteSchedule(int $id): Response|JsonResponse
    {
        PaySchedule::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StorePayScheduleRequest $request): PaySchedule
    {
        $this->rejectTakenName($request, null);

        return PaySchedule::create($request->buildScheduleAttributes());
    }

    private function updateWithinLock(UpdatePayScheduleRequest $request, int $id): JsonResponse
    {
        $schedule = PaySchedule::lockForUpdate()->findOrFail($id);
        $this->rejectTakenName($request, $id);
        $scheduleAttributes = $request->buildScheduleAttributes();

        if ($schedule->hasPeriods() && $schedule->isRuleChange($scheduleAttributes)) {
            return $this->buildRefusal(self::RULES_LOCKED_MESSAGE);
        }

        $schedule->update($scheduleAttributes);

        return response()->json(['pay_schedule' => PayScheduleResource::make($schedule)]);
    }

    private function deactivateWithinLock(int $id): JsonResponse
    {
        $schedule = PaySchedule::lockForUpdate()->findOrFail($id);

        if ($schedule->is_default) {
            return $this->buildRefusal(self::DEFAULT_LOCKED_MESSAGE);
        }

        $schedule->forceFill(['is_active' => false])->save();

        return response()->json(['pay_schedule' => PayScheduleResource::make($schedule)]);
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so an assignment or period write for this schedule cannot slip in between the used check and the delete
        $schedule = PaySchedule::lockForUpdate()->findOrFail($id);

        if ($schedule->is_default) {
            return $this->buildRefusal(self::DEFAULT_LOCKED_MESSAGE);
        }

        if ($schedule->isUsed()) {
            return $this->buildRefusal(self::USED_DELETE_MESSAGE);
        }

        $schedule->periods()->delete();
        $schedule->delete();

        return response()->noContent();
    }

    private function rejectTakenName(StorePayScheduleRequest $request, ?int $ownId): void
    {
        $isNameTaken = PaySchedule::withSameName($request->validated('name'))
            ->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))
            ->lockForUpdate()
            ->exists();

        if ($isNameTaken) {
            throw ValidationException::withMessages(['name' => StoreDepartmentRequest::NAME_TAKEN_MESSAGE]);
        }
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
