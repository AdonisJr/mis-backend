<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListEmployeeAuditLogsRequest;
use App\Http\Requests\RevealEmployeeFieldRequest;
use App\Http\Resources\EmployeeAuditLogResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Support\EmployeeAuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class HrEmployeeAuditController extends Controller
{
    use SearchesPaginatedLists;

    private const RELATIONS = ['actor', 'employee'];

    public function revealField(RevealEmployeeFieldRequest $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $fieldName = $request->validated('field');
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_REVEAL, [$fieldName]);

        return response()->json(['field' => $fieldName, 'value' => $employee->{$fieldName}]);
    }

    public function listEmployeeAuditLogs(ListEmployeeAuditLogsRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);

        return $this->buildLogPage($request, EmployeeAuditLog::where('employee_id', $id));
    }

    public function listAuditLogs(ListEmployeeAuditLogsRequest $request): JsonResponse
    {
        $logQuery = EmployeeAuditLog::query()->when($request->filled('employee_id'), fn ($query) => $query->where('employee_id', $request->validated('employee_id')));

        return $this->buildLogPage($request, $logQuery);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    /**
     * @param  Builder<EmployeeAuditLog>  $logQuery
     */
    private function buildLogPage(ListEmployeeAuditLogsRequest $request, Builder $logQuery): JsonResponse
    {
        $logPage = $logQuery
            ->with(self::RELATIONS)
            ->when($request->filled('action'), fn ($query) => $query->where('action', $request->validated('action')))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'audit_logs' => EmployeeAuditLogResource::collection($logPage->getCollection()),
            'meta' => $this->buildPageMeta($logPage),
        ]);
    }
}
