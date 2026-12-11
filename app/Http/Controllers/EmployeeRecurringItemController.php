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
        EmployeeRecurringItem::findOrFail($id);
        $item = DB::transaction(fn () => $this->updateWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);

        if ($item === null) {
            return $this->buildSeparatedRefusal();
        }

        return response()->json(['recurring_item' => EmployeeRecurringItemResource::make($item->load(self::RELATIONS))]);
    }

    public function deleteItem(int $id): Response
    {
        EmployeeRecurringItem::findOrFail($id)->delete();

        return response()->noContent();
    }

    private function createWithinLock(StoreEmployeeRecurringItemRequest $request, int $id): ?EmployeeRecurringItem
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        return $employee->recurringItems()->create($this->buildItemAttributes($request));
    }

    private function updateWithinLock(UpdateEmployeeRecurringItemRequest $request, int $id): ?EmployeeRecurringItem
    {
        $employee = Employee::lockForUpdate()->findOrFail(EmployeeRecurringItem::findOrFail($id)->employee_id);

        if ($employee->isSeparated()) {
            return null;
        }

        $item = EmployeeRecurringItem::lockForUpdate()->findOrFail($id);
        $item->update($this->buildItemAttributes($request));

        return $item;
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
