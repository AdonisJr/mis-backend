<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ShowArAgingRequest;
use App\Http\Requests\ShowAsOfReportRequest;
use App\Http\Requests\ShowCheckRegisterRequest;
use App\Http\Requests\ShowGovernmentReceivablesRequest;
use App\Http\Requests\ShowIncomeStatementRequest;
use App\Http\Requests\ShowRemittanceDueRequest;
use App\Http\Requests\ShowTrialBalanceRequest;
use App\Models\Assessment;
use App\Support\ArAgingBuilder;
use App\Support\BalanceSheetBuilder;
use App\Support\CheckRegisterBuilder;
use App\Support\GovernmentReceivablesBuilder;
use App\Support\IncomeStatementBuilder;
use App\Support\RemittanceDueBuilder;
use App\Support\TrialBalanceBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class FinancialReportController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['students.lrn', 'students.first_name', 'students.middle_name', 'students.last_name'];

    public function showTrialBalance(ShowTrialBalanceRequest $request): JsonResponse
    {
        $trialBalanceBuilder = new TrialBalanceBuilder($request->validated('as_of'), $request->boolean('exclude_closing'));
        $type = $request->filled('type') ? $request->validated('type') : null;

        return response()->json([
            'trial_balance' => $trialBalanceBuilder->build($type, $request->boolean('include_zero')),
        ]);
    }

    public function showIncomeStatement(ShowIncomeStatementRequest $request): JsonResponse
    {
        $statementBuilder = new IncomeStatementBuilder($request->validated('from'), $request->validated('to'));

        return response()->json(['income_statement' => $statementBuilder->build()]);
    }

    public function showCheckRegister(ShowCheckRegisterRequest $request): JsonResponse
    {
        $registerBuilder = new CheckRegisterBuilder($request->validated('from'), $request->validated('to'));
        $sourceAccountId = $request->filled('source_account_id') ? $request->integer('source_account_id') : null;
        $paymentMethod = $request->filled('payment_method') ? $request->validated('payment_method') : null;

        return response()->json(['check_register' => $registerBuilder->build($sourceAccountId, $paymentMethod)]);
    }

    public function showRemittanceDue(ShowRemittanceDueRequest $request): JsonResponse
    {
        $dueBuilder = new RemittanceDueBuilder($request->integer('year'), $request->integer('month'));

        return response()->json(['remittance_due' => $dueBuilder->build()]);
    }

    public function showBalanceSheet(ShowAsOfReportRequest $request): JsonResponse
    {
        return response()->json(['balance_sheet' => (new BalanceSheetBuilder($request->validated('as_of')))->build()]);
    }

    public function showArAging(ShowArAgingRequest $request): JsonResponse
    {
        $asOf = $request->validated('as_of');
        $currentAssessments = Assessment::with(Assessment::AGING_RELATIONS)->currentOn($asOf)->get();
        $listedIds = $this->buildAgingListQuery($request)->pluck('assessments.id');

        return response()->json(['ar_aging' => (new ArAgingBuilder($asOf))->build($currentAssessments, $listedIds)]);
    }

    public function showGovernmentReceivables(ShowGovernmentReceivablesRequest $request): JsonResponse
    {
        $receivablesBuilder = new GovernmentReceivablesBuilder($request->validated('as_of'));
        $schoolYearId = $request->filled('school_year_id') ? $request->integer('school_year_id') : null;
        $discountTypeId = $request->filled('discount_type_id') ? $request->integer('discount_type_id') : null;

        return response()->json(['government_receivables' => $receivablesBuilder->build($schoolYearId, $discountTypeId)]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    /** @return Builder<Assessment> */
    private function buildAgingListQuery(ShowArAgingRequest $request): Builder
    {
        $agingQuery = Assessment::query()
            ->select('assessments.id')
            ->join('students', 'students.id', '=', 'assessments.student_id')
            ->join('school_years', 'school_years.id', '=', 'assessments.school_year_id')
            ->currentOn($request->validated('as_of'))
            ->when($request->filled('school_year_id'), fn (Builder $query) => $query->where('assessments.school_year_id', $request->validated('school_year_id')))
            ->when($request->filled('grade_level_id'), fn (Builder $query) => $query->where('assessments.grade_level_id', $request->validated('grade_level_id')))
            ->orderBy('students.last_name')
            ->orderBy('students.first_name')
            ->orderBy('students.id')
            ->orderBy('school_years.start_date')
            ->orderBy('assessments.id');

        $this->applySearch($agingQuery, (string) $request->validated('search'));

        return $agingQuery;
    }
}
