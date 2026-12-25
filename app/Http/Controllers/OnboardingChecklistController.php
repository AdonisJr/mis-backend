<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListOnboardingChecklistsRequest;
use App\Http\Requests\StoreOnboardingChecklistRequest;
use App\Http\Requests\UpdateOnboardingChecklistItemRequest;
use App\Http\Resources\OnboardingChecklistResource;
use App\Http\Resources\OnboardingChecklistRowResource;
use App\Models\Employee;
use App\Models\EmployeeOnboardingChecklist;
use App\Models\EmployeeOnboardingChecklistItem;
use App\Models\OnboardingChecklistTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class OnboardingChecklistController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['employee_no', 'last_name', 'first_name'];

    private const DETAIL_RELATIONS = ['items.documentType', 'items.doneBy'];

    public function listChecklists(ListOnboardingChecklistsRequest $request): JsonResponse
    {
        $listQuery = EmployeeOnboardingChecklist::with('employee.department')
            ->withCount(['items', 'items as pending_items_count' => fn (Builder $itemQuery) => $itemQuery->where('is_done', false)])
            ->when($request->validated('status') === ListOnboardingChecklistsRequest::STATUS_PENDING, fn (Builder $query) => $query->whereHas('items', fn (Builder $itemQuery) => $itemQuery->where('is_done', false)))
            ->when($request->validated('status') === ListOnboardingChecklistsRequest::STATUS_COMPLETE, fn (Builder $query) => $query->whereDoesntHave('items', fn (Builder $itemQuery) => $itemQuery->where('is_done', false)))
            ->orderByDesc('id');
        $searchText = (string) $request->validated('search');

        if ($searchText !== '') {
            $listQuery->whereHas('employee', fn (Builder $employeeQuery) => $this->applySearch($employeeQuery, $searchText));
        }

        $checklistPage = $listQuery->paginate();

        return response()->json([
            'onboarding_checklists' => OnboardingChecklistRowResource::collection($checklistPage->getCollection()),
            'meta' => $this->buildPageMeta($checklistPage),
        ]);
    }

    public function showEmployeeChecklist(int $id): JsonResponse
    {
        $checklist = Employee::findOrFail($id)->onboardingChecklist()->with(self::DETAIL_RELATIONS)->first();

        return response()->json(['onboarding_checklist' => $checklist === null ? null : OnboardingChecklistResource::make($checklist)]);
    }

    public function createEmployeeChecklist(StoreOnboardingChecklistRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $checklist = DB::transaction(fn () => $this->createWithinLock($request->validated('onboarding_template_id'), $id), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['onboarding_checklist' => OnboardingChecklistResource::make($checklist->load(self::DETAIL_RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateItem(UpdateOnboardingChecklistItemRequest $request, int $id): JsonResponse
    {
        EmployeeOnboardingChecklistItem::findOrFail($id);
        $item = DB::transaction(function () use ($request, $id) {
            $lockedItem = EmployeeOnboardingChecklistItem::lockForUpdate()->findOrFail($id);

            // the same state again keeps the first date and the first person
            if ($lockedItem->is_done !== $request->boolean('is_done')) {
                $lockedItem->markDone($request->boolean('is_done') ? $request->user() : null);
            }

            return $lockedItem;
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['onboarding_checklist' => OnboardingChecklistResource::make($item->checklist->load(self::DETAIL_RELATIONS))]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(int $templateId, int $employeeId): EmployeeOnboardingChecklist
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);

        if ($employee->isSeparated()) {
            throw ValidationException::withMessages(['employee' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);
        }

        if ($employee->onboardingChecklist()->exists()) {
            throw ValidationException::withMessages(['employee' => EmployeeOnboardingChecklist::CHECKLIST_EXISTS_MESSAGE]);
        }

        return OnboardingChecklistTemplate::findOrFail($templateId)->instantiateFor($employee);
    }
}
