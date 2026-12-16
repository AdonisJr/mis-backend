<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmployeeRecurringItemRequest;
use App\Http\Requests\UpdateEmployeeRecurringItemRequest;
use App\Http\Resources\EmployeeRecurringItemResource;
use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use App\Models\PaySchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EmployeeRecurringItemController extends Controller
{
    private const RELATIONS = ['payItemType'];

    public function listItems(int $id): JsonResponse
    {
        $items = Employee::findOrFail($id)->recurringItems()->with(self::RELATIONS)->orderByDesc('start_date')->orderByDesc('id')->get();

        return response()->json(['recurring_items' => EmployeeRecurringItemResource::collection($items)]);
    }

    public function createItem(StoreEmployeeRecurringItemRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $item = DB::transaction(fn () => $this->createWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);

        if ($item === null) {
            return $this->buildSeparatedRefusal();
        }

        return response()->json(['recurring_item' => EmployeeRecurringItemResource::make($item->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateItem(UpdateEmployeeRecurringItemRequest $request, int $id): JsonResponse
    {
        // read before the transaction opens, so the employee lock is its first statement
        $employeeId = EmployeeRecurringItem::findOrFail($id)->employee_id;
        $item = DB::transaction(fn () => $this->updateWithinLock($request, $id, $employeeId), PaySchedule::TRANSACTION_ATTEMPTS);

        if ($item instanceof JsonResponse) {
            return $item;
        }

        if ($item === null) {
            return $this->buildSeparatedRefusal();
        }

        return response()->json(['recurring_item' => EmployeeRecurringItemResource::make($item->load(self::RELATIONS))]);
    }

    public function deleteItem(int $id): Response
    {
        $employeeId = EmployeeRecurringItem::findOrFail($id)->employee_id;
        $refusal = DB::transaction(fn () => $this->deleteWithinLock($id, $employeeId), PaySchedule::TRANSACTION_ATTEMPTS);

        return $refusal ?? response()->noContent();
    }

    private function createWithinLock(StoreEmployeeRecurringItemRequest $request, int $id): ?EmployeeRecurringItem
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        return $employee->recurringItems()->create($this->buildItemAttributes($request));
    }

    private function updateWithinLock(UpdateEmployeeRecurringItemRequest $request, int $id, int $employeeId): EmployeeRecurringItem|JsonResponse|null
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);

        if ($employee->isSeparated()) {
            return null;
        }

        $item = EmployeeRecurringItem::lockForUpdate()->findOrFail($id);
        $attributes = $this->buildItemAttributes($request);
        $lockError = $item->findLockError($attributes);

        if ($lockError !== null) {
            return response()->json($lockError, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $item->update($attributes);

        return $item;
    }

    // lock order: employee, then the item; an item an approved payroll run used stays as the payslip history
    private function deleteWithinLock(int $id, int $employeeId): ?JsonResponse
    {
        Employee::lockForUpdate()->findOrFail($employeeId);
        $item = EmployeeRecurringItem::lockForUpdate()->findOrFail($id);

        if ($item->findLockedThrough() !== null) {
            return response()->json(['message' => EmployeeRecurringItem::LOCKED_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $item->delete();

        return null;
    }

    /** @return array<string, mixed> the item columns; an optional end date left out of the body is cleared */
    private function buildItemAttributes(StoreEmployeeRecurringItemRequest $request): array
    {
        return ['end_date' => null, ...$request->validated()];
    }

    private function buildSeparatedRefusal(): JsonResponse
    {
        return response()->json(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
