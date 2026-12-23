<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListThirteenthMonthRequest;
use App\Http\Requests\StoreThirteenthMonthRunRequest;
use App\Http\Resources\PayrollRunResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Support\EmployeeAuditTrail;
use App\Support\ThirteenthMonthPreviewBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ThirteenthMonthController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['employee_no', 'last_name', 'first_name'];

    public function listPreview(ListThirteenthMonthRequest $request): JsonResponse
    {
        $year = (int) $request->validated('year');
        $percent = $request->filled('percent') ? (int) $request->validated('percent') : null;
        $builder = new ThirteenthMonthPreviewBuilder($year, $percent);
        $listQuery = Employee::active()
            ->with('department')
            ->whereIn('id', PayrollRunLine::lockedInPayYear($year)->select('employee_id'))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $employeePage = $listQuery->paginate();
        (new EmployeeAuditTrail($request, null))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['thirteenth_month:'.$year]);

        return response()->json([
            'thirteenth_month' => $builder->buildHeader(),
            'employees' => $builder->buildRows($employeePage->getCollection()),
            'meta' => $this->buildPageMeta($employeePage),
        ]);
    }

    public function createRun(StoreThirteenthMonthRunRequest $request): JsonResponse
    {
        $run = DB::transaction(fn () => $this->createWithinLock($request), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->json(['payroll_run' => PayrollRunResource::make($run->loadHeader())], Response::HTTP_CREATED);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreThirteenthMonthRunRequest $request): PayrollRun
    {
        $payDate = CarbonImmutable::parse($request->validated('pay_date'));
        $run = new PayrollRun([
            'type' => PayrollRun::TYPE_OFF_CYCLE,
            'purpose' => PayrollRun::PURPOSE_THIRTEENTH_MONTH,
            'pay_date' => $payDate->toDateString(),
            'month_start' => $payDate->startOfMonth()->toDateString(),
            'thirteenth_month_percent' => $request->filled('percent') ? (int) $request->validated('percent') : null,
        ]);
        $run->forceFill(['prepared_by' => $request->user()->id])->save();
        $run->addMembers($request->validated('employee_ids'));
        $run->addPreparer($request->user());

        return $run;
    }
}
