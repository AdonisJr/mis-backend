<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\EndBenefitEnrollmentRequest;
use App\Http\Requests\ListBenefitEnrollmentsRequest;
use App\Http\Requests\StoreBenefitEnrollmentRequest;
use App\Http\Resources\BenefitEnrollmentResource;
use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Support\EmployeeAuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class BenefitEnrollmentController extends Controller
{
    use SearchesPaginatedLists;

    public function listEmployeeEnrollments(int $id): JsonResponse
    {
        $enrollments = Employee::findOrFail($id)->benefitEnrollments()->with(BenefitEnrollment::RELATIONS)->orderByDesc('effective_date')->orderByDesc('id')->get();

        return response()->json(['benefit_enrollments' => BenefitEnrollmentResource::collection($enrollments)]);
    }

    public function listPlanEnrollments(ListBenefitEnrollmentsRequest $request, int $id): JsonResponse
    {
        $enrollmentPage = BenefitPlan::findOrFail($id)->enrollments()
            ->with(BenefitEnrollment::RELATIONS)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'benefit_enrollments' => BenefitEnrollmentResource::collection($enrollmentPage->getCollection()),
            'meta' => $this->buildPageMeta($enrollmentPage),
        ]);
    }

    public function createEnrollment(StoreBenefitEnrollmentRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $enrollment = DB::transaction(fn () => $this->createWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        if ($enrollment === null) {
            return $this->buildRefusal(HrEmployeeController::SEPARATED_EDIT_MESSAGE);
        }

        return response()->json(['benefit_enrollment' => BenefitEnrollmentResource::make($enrollment->load(BenefitEnrollment::RELATIONS))], Response::HTTP_CREATED);
    }

    public function endEnrollment(EndBenefitEnrollmentRequest $request, int $id): JsonResponse
    {
        // read before the transaction opens, so the employee lock is its first statement
        $employeeId = BenefitEnrollment::findOrFail($id)->employee_id;
        $enrollment = DB::transaction(fn () => $this->endWithinLock($request, $employeeId), Employee::TRANSACTION_ATTEMPTS);

        if ($enrollment === null) {
            return $this->buildRefusal(BenefitEnrollment::ALREADY_ENDED_MESSAGE);
        }

        return response()->json(['benefit_enrollment' => BenefitEnrollmentResource::make($enrollment->load(BenefitEnrollment::RELATIONS))]);
    }

    public function deleteEnrollment(Request $request, int $id): Response|JsonResponse
    {
        $employeeId = BenefitEnrollment::findOrFail($id)->employee_id;
        $refusal = DB::transaction(fn () => $this->deleteWithinLock($request, $employeeId), Employee::TRANSACTION_ATTEMPTS);

        return $refusal === null ? response()->noContent() : $this->buildRefusal($refusal);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function createWithinLock(StoreBenefitEnrollmentRequest $request, int $id): ?BenefitEnrollment
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $this->rejectUnavailableDate($request, $employee);
        $this->rejectInactivePlan((int) $request->validated('benefit_plan_id'));
        $enrollment = $employee->benefitEnrollments()->create($request->safe()->except('dependent_ids'));
        $enrollment->dependents()->sync($request->validated('dependent_ids', []));
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_CREATE, [BenefitEnrollment::AUDIT_FIELD]);

        return $enrollment;
    }

    private function rejectUnavailableDate(StoreBenefitEnrollmentRequest $request, Employee $employee): void
    {
        $effectiveDate = $request->validated('effective_date');
        $isOverlapping = $employee->benefitEnrollments()
            ->where('benefit_plan_id', $request->validated('benefit_plan_id'))
            ->notEndedBefore($effectiveDate)
            ->lockForUpdate()
            ->exists();

        if ($isOverlapping) {
            throw ValidationException::withMessages(['effective_date' => BenefitEnrollment::OVERLAP_MESSAGE]);
        }

        $lockedThrough = BenefitEnrollment::findEmployeeLockedThrough($employee);

        if ($lockedThrough !== null && $effectiveDate <= $lockedThrough) {
            throw ValidationException::withMessages(['effective_date' => BenefitEnrollment::EFFECTIVE_DATE_LOCKED_MESSAGE]);
        }
    }

    // the plan is locked so a deactivation cannot slip in between validation and the write
    private function rejectInactivePlan(int $planId): void
    {
        if (! BenefitPlan::lockForUpdate()->findOrFail($planId)->is_active) {
            throw ValidationException::withMessages(['benefit_plan_id' => BenefitEnrollment::INACTIVE_PLAN_MESSAGE]);
        }
    }

    private function endWithinLock(EndBenefitEnrollmentRequest $request, int $employeeId): ?BenefitEnrollment
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);
        $enrollment = BenefitEnrollment::lockForUpdate()->findOrFail((int) $request->route('id'));

        if ($enrollment->status === BenefitEnrollment::STATUS_ENDED) {
            return null;
        }

        $endDate = $request->validated('end_date');
        $lockedThrough = $enrollment->findLockedThrough();

        if ($lockedThrough !== null && $endDate < $lockedThrough) {
            throw ValidationException::withMessages(['end_date' => BenefitEnrollment::END_DATE_LOCKED_MESSAGE]);
        }

        $enrollment->forceFill(['status' => BenefitEnrollment::STATUS_ENDED, 'end_date' => $endDate])->save();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, BenefitEnrollment::ENDED_AUDIT_FIELDS);

        return $enrollment;
    }

    /** @return string|null the refusal message, or null when the enrollment was deleted */
    private function deleteWithinLock(Request $request, int $employeeId): ?string
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);

        if ($employee->isSeparated()) {
            return HrEmployeeController::SEPARATED_EDIT_MESSAGE;
        }

        $enrollment = BenefitEnrollment::lockForUpdate()->findOrFail((int) $request->route('id'));

        if ($enrollment->findLockedThrough() !== null) {
            return BenefitEnrollment::USED_DELETE_MESSAGE;
        }

        $enrollment->delete();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, [BenefitEnrollment::AUDIT_FIELD]);

        return null;
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
