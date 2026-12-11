<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignEmployeePayScheduleRequest;
use App\Http\Resources\EmployeePayScheduleResource;
use App\Models\Employee;
use App\Models\EmployeePaySchedule;
use App\Models\PaySchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EmployeePayScheduleController extends Controller
{
    private const RELATIONS = ['paySchedule'];

    public function listAssignments(int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $assignments = $employee->payScheduleAssignments()->with(self::RELATIONS)->orderByDesc('effective_from')->orderByDesc('id')->get();

        return response()->json([
            'pay_schedule_assignments' => EmployeePayScheduleResource::collection($assignments),
            'current_assignment' => $this->buildCurrentAssignment($employee),
        ]);
    }

    public function assignSchedule(AssignEmployeePayScheduleRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $assignment = DB::transaction(fn () => $this->assignWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);

        if ($assignment === null) {
            return response()->json(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'pay_schedule_assignment' => EmployeePayScheduleResource::make($assignment->load(self::RELATIONS)),
            'current_assignment' => $this->buildCurrentAssignment($assignment->employee),
        ], Response::HTTP_CREATED);
    }

    private function assignWithinLock(AssignEmployeePayScheduleRequest $request, int $id): ?EmployeePaySchedule
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $this->rejectInactiveSchedule($request->validated('pay_schedule_id'));
        $this->rejectStaleEffectiveFrom($employee, $request->validated('effective_from'));
        $assignment = $employee->payScheduleAssignments()->create([
            'pay_schedule_id' => $request->validated('pay_schedule_id'),
            'effective_from' => $request->validated('effective_from'),
        ]);

        return $assignment->setRelation('employee', $employee);
    }

    // re-checked under the schedule lock, so a concurrent deactivate or delete cannot slip past the request check
    private function rejectInactiveSchedule(int|string $scheduleId): void
    {
        $schedule = PaySchedule::lockForUpdate()->find($scheduleId);

        if ($schedule === null || ! $schedule->is_active) {
            throw ValidationException::withMessages(['pay_schedule_id' => AssignEmployeePayScheduleRequest::INACTIVE_SCHEDULE_MESSAGE]);
        }
    }

    // re-checked under the employee lock, because two requests can pass the request-level check together
    private function rejectStaleEffectiveFrom(Employee $employee, string $effectiveFrom): void
    {
        $latestAssignment = $employee->findLatestPayScheduleAssignment();

        if ($latestAssignment === null || $effectiveFrom > $latestAssignment->effective_from->toDateString()) {
            return;
        }

        throw ValidationException::withMessages(['effective_from' => AssignEmployeePayScheduleRequest::EFFECTIVE_FROM_MESSAGE]);
    }

    private function buildCurrentAssignment(Employee $employee): ?EmployeePayScheduleResource
    {
        $currentAssignment = $employee->findPayScheduleAssignmentOn(today());

        return $currentAssignment === null ? null : EmployeePayScheduleResource::make($currentAssignment->load(self::RELATIONS));
    }
}
