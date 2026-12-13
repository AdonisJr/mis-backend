<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListHrCatalogRequest;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StoreWorkScheduleRequest;
use App\Http\Requests\UpdateWorkScheduleRequest;
use App\Http\Resources\WorkScheduleResource;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class WorkScheduleController extends Controller
{
    use SearchesPaginatedLists;

    public const DEFAULT_LOCKED_MESSAGE = 'The default work schedule cannot be deactivated or deleted.';

    public const USED_DELETE_MESSAGE = 'The work schedule is assigned to employees and cannot be deleted. Deactivate it instead.';

    private const SEARCH_COLUMNS = ['name'];

    public function listSchedules(ListHrCatalogRequest $request): JsonResponse
    {
        $listQuery = WorkSchedule::query()
            ->with('days')
            ->withExists('employeeAssignments')
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->orderBy('name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));

        return response()->json(['work_schedules' => WorkScheduleResource::collection($listQuery->get())]);
    }

    public function showSchedule(int $id): JsonResponse
    {
        return response()->json(['work_schedule' => WorkScheduleResource::make(WorkSchedule::with('days')->findOrFail($id))]);
    }

    public function createSchedule(StoreWorkScheduleRequest $request): JsonResponse
    {
        $schedule = DB::transaction(fn () => $this->createWithinLock($request), WorkSchedule::TRANSACTION_ATTEMPTS);

        return response()->json(['work_schedule' => WorkScheduleResource::make($schedule)], Response::HTTP_CREATED);
    }

    public function updateSchedule(UpdateWorkScheduleRequest $request, int $id): JsonResponse
    {
        WorkSchedule::findOrFail($id);
        $schedule = DB::transaction(fn () => $this->updateWithinLock($request, $id), WorkSchedule::TRANSACTION_ATTEMPTS);

        return response()->json(['work_schedule' => WorkScheduleResource::make($schedule)]);
    }

    public function deactivateSchedule(int $id): JsonResponse
    {
        WorkSchedule::findOrFail($id);

        return DB::transaction(fn () => $this->deactivateWithinLock($id), WorkSchedule::TRANSACTION_ATTEMPTS);
    }

    public function reactivateSchedule(int $id): JsonResponse
    {
        $schedule = WorkSchedule::with('days')->findOrFail($id);
        $schedule->forceFill(['is_active' => true])->save();

        return response()->json(['work_schedule' => WorkScheduleResource::make($schedule)]);
    }

    public function deleteSchedule(int $id): Response|JsonResponse
    {
        WorkSchedule::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), WorkSchedule::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreWorkScheduleRequest $request): WorkSchedule
    {
        $this->rejectTakenName($request, null);
        $schedule = WorkSchedule::create($request->buildScheduleAttributes());
        $schedule->days()->createMany($request->buildDayRows());

        return $schedule->load('days');
    }

    private function updateWithinLock(UpdateWorkScheduleRequest $request, int $id): WorkSchedule
    {
        $schedule = WorkSchedule::lockForUpdate()->findOrFail($id);
        $this->rejectTakenName($request, $id);
        $schedule->update($request->buildScheduleAttributes());
        WorkScheduleDay::where('work_schedule_id', $id)->delete();
        $schedule->days()->createMany($request->buildDayRows());

        return $schedule->load('days');
    }

    private function deactivateWithinLock(int $id): JsonResponse
    {
        $schedule = WorkSchedule::with('days')->lockForUpdate()->findOrFail($id);

        if ($schedule->is_default) {
            return $this->buildRefusal(self::DEFAULT_LOCKED_MESSAGE);
        }

        $schedule->forceFill(['is_active' => false])->save();

        return response()->json(['work_schedule' => WorkScheduleResource::make($schedule)]);
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so an assignment write for this schedule cannot slip in between the used check and the delete
        $schedule = WorkSchedule::lockForUpdate()->findOrFail($id);

        if ($schedule->is_default) {
            return $this->buildRefusal(self::DEFAULT_LOCKED_MESSAGE);
        }

        if ($schedule->isUsed()) {
            return $this->buildRefusal(self::USED_DELETE_MESSAGE);
        }

        WorkScheduleDay::where('work_schedule_id', $id)->delete();
        $schedule->delete();

        return response()->noContent();
    }

    private function rejectTakenName(StoreWorkScheduleRequest $request, ?int $ownId): void
    {
        $isNameTaken = WorkSchedule::withSameName($request->validated('name'))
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
