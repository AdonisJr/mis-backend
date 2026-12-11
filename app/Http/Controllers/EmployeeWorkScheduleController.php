<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignEmployeeWorkScheduleRequest;
use App\Http\Resources\EmployeeWorkScheduleResource;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\WorkSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EmployeeWorkScheduleController extends Controller
{
    private const RELATIONS = ['workSchedule'];

    public function listAssignments(int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $assignments = $employee->workScheduleAssignments()->with(self::RELATIONS)->orderByDesc('effective_from')->orderByDesc('id')->get();

        return response()->json([
            'work_schedule_assignments' => EmployeeWorkScheduleResource::collection($assignments),
            'current_assignment' => $this->buildCurrentAssignment($employee),
        ]);
    }

    public function assignSchedule(AssignEmployeeWorkScheduleRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $assignment = DB::transaction(fn () => $this->assignWithinLock($request, $id), WorkSchedule::TRANSACTION_ATTEMPTS);

        if ($assignment === null) {
            return response()->json(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'work_schedule_assignment' => EmployeeWorkScheduleResource::make($assignment->load(self::RELATIONS)),
            'current_assignment' => $this->buildCurrentAssignment($assignment->employee),
        ], Response::HTTP_CREATED);
    }

    private function assignWithinLock(AssignEmployeeWorkScheduleRequest $request, int $id): ?EmployeeWorkSchedule
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $this->rejectInactiveSchedule($request->validated('work_schedule_id'));
        $this->rejectStaleEffectiveFrom($employee, $request->validated('effective_from'));
        $assignment = $employee->workScheduleAssignments()->create([
            'work_schedule_id' => $request->validated('work_schedule_id'),
            'effective_from' => $request->validated('effective_from'),
        ]);

        return $assignment->setRelation('employee', $employee);
    }

    // re-checked under the schedule lock, so a concurrent deactivate or delete cannot slip past the request check
    private function rejectInactiveSchedule(int|string $scheduleId): void
    {
        $schedule = WorkSchedule::lockForUpdate()->find($scheduleId);

        if ($schedule === null || ! $schedule->is_active) {
            throw ValidationException::withMessages(['work_schedule_id' => AssignEmployeeWorkScheduleRequest::INACTIVE_SCHEDULE_MESSAGE]);
        }
    }

    // re-checked under the employee lock, because two requests can pass the request-level check together
    private function rejectStaleEffectiveFrom(Employee $employee, string $effectiveFrom): void
    {
        $latestAssignment = $employee->findLatestWorkScheduleAssignment();

        if ($latestAssignment === null || $effectiveFrom > $latestAssignment->effective_from->toDateString()) {
            return;
        }

        throw ValidationException::withMessages(['effective_from' => AssignEmployeeWorkScheduleRequest::EFFECTIVE_FROM_MESSAGE]);
    }

    private function buildCurrentAssignment(Employee $employee): ?EmployeeWorkScheduleResource
    {
        $currentAssignment = $employee->findWorkScheduleAssignmentOn(today());

        return $currentAssignment === null ? null : EmployeeWorkScheduleResource::make($currentAssignment->load(self::RELATIONS));
    }
}
