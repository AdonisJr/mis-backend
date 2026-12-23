<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListTaxAnnualizationRequest;
use App\Http\Requests\StoreAnnualizationRunRequest;
use App\Http\Resources\PayrollRunResource;
use App\Http\Resources\TaxAnnualizationResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\TaxAnnualization;
use App\Support\AnnualizationPreviewBuilder;
use App\Support\EmployeeAuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TaxAnnualizationController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['employee_no', 'last_name', 'first_name'];

    public function listPreview(ListTaxAnnualizationRequest $request): JsonResponse
    {
        $year = (int) $request->validated('year');
        $builder = new AnnualizationPreviewBuilder($year);
        $listQuery = Employee::active()
            ->with('department')
            ->whereIn('id', PayrollRunLine::lockedInPayYear($year)->select('employee_id'))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $employeePage = $listQuery->paginate();
        (new EmployeeAuditTrail($request, null))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['annualization:'.$year]);

        return response()->json([
            'annualization' => $builder->buildHeader(),
            'employees' => $builder->buildRows($employeePage->getCollection()),
            'meta' => $this->buildPageMeta($employeePage),
        ]);
    }

    public function createRun(StoreAnnualizationRunRequest $request): JsonResponse
    {
        $run = DB::transaction(fn () => $this->createWithinLock($request), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->json(['payroll_run' => PayrollRunResource::make($run->loadHeader())], Response::HTTP_CREATED);
    }

    public function listResults(ListTaxAnnualizationRequest $request): JsonResponse
    {
        $year = (int) $request->validated('year');
        $matchingEmployees = Employee::query();
        $this->applySearch($matchingEmployees, (string) $request->validated('search'));
        $resultPage = TaxAnnualization::with(['employee.department', 'run'])
            ->where('year', $year)
            ->whereIn('employee_id', $matchingEmployees->select('id'))
            ->orderByDesc('id')
            ->paginate();
        (new EmployeeAuditTrail($request, null))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['tax_annualizations:'.$year]);

        return response()->json([
            'tax_annualizations' => TaxAnnualizationResource::collection($resultPage->getCollection()),
            'meta' => $this->buildPageMeta($resultPage),
        ]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreAnnualizationRunRequest $request): PayrollRun
    {
        $payDate = CarbonImmutable::parse($request->validated('pay_date'));
        $run = new PayrollRun([
            'type' => PayrollRun::TYPE_OFF_CYCLE,
            'purpose' => PayrollRun::PURPOSE_ANNUALIZATION,
            'pay_date' => $payDate->toDateString(),
            'month_start' => $payDate->startOfMonth()->toDateString(),
        ]);
        $run->forceFill(['prepared_by' => $request->user()->id])->save();
        $run->addMembers($request->validated('employee_ids'));
        $run->addPreparer($request->user());

        return $run;
    }
}
