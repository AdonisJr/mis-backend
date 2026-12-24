<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShowBir2316Request;
use App\Http\Requests\ShowGovernmentMonthReportRequest;
use App\Http\Requests\ShowGovernmentYearReportRequest;
use App\Http\Requests\ShowLoanRemittanceRequest;
use App\Models\Role;
use App\Models\StatutoryTableVersion;
use App\Support\AlphalistBuilder;
use App\Support\Bir1601cWorksheetBuilder;
use App\Support\Bir2316Builder;
use App\Support\GovernmentReportAudit;
use App\Support\LoanRemittanceBuilder;
use App\Support\PagIbigContributionBuilder;
use App\Support\PayrollMonthSource;
use App\Support\PhilHealthRemittanceBuilder;
use App\Support\SssContributionListBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// report lists return every row without pagination: a filing needs the whole list
class GovernmentReportController extends Controller
{
    private const REFERENCE_FORMATS = [
        'sss' => 'sss_contribution_list:%s',
        'philhealth' => 'philhealth_remittance:%s',
        'pagibig' => 'pagibig_contributions:%s',
        'loans' => 'loan_remittance:%s',
        'bir_2316' => 'bir_2316:%d',
        'alphalist' => 'alphalist:%d',
    ];

    private const AUDITED_FIELDS = [
        'sss' => ['sss_no'],
        'philhealth' => ['philhealth_no'],
        'pagibig' => ['pagibig_mid'],
        'tin' => ['tin'],
    ];

    public function showSssContributionList(ShowGovernmentMonthReportRequest $request): JsonResponse
    {
        $source = $this->buildMonthSource($request);
        $report = (new SssContributionListBuilder($source))->build($this->isDetailedFor($request));
        $this->buildAudit($request, self::REFERENCE_FORMATS['sss'], $source->getMonthKey())->recordViews($report['employees'], self::AUDITED_FIELDS['sss']);

        return response()->json(['sss_contribution_list' => $report]);
    }

    public function showPhilHealthRemittance(ShowGovernmentMonthReportRequest $request): JsonResponse
    {
        $source = $this->buildMonthSource($request);
        $report = (new PhilHealthRemittanceBuilder($source))->build($this->isDetailedFor($request));
        $this->buildAudit($request, self::REFERENCE_FORMATS['philhealth'], $source->getMonthKey())->recordViews($report['employees'], self::AUDITED_FIELDS['philhealth']);

        return response()->json(['philhealth_remittance' => $report]);
    }

    public function showPagIbigContributions(ShowGovernmentMonthReportRequest $request): JsonResponse
    {
        $source = $this->buildMonthSource($request);
        $report = (new PagIbigContributionBuilder($source))->build($this->isDetailedFor($request));
        $this->buildAudit($request, self::REFERENCE_FORMATS['pagibig'], $source->getMonthKey())->recordViews($report['employees'], self::AUDITED_FIELDS['pagibig']);

        return response()->json(['pagibig_contributions' => $report]);
    }

    public function showLoanRemittance(ShowLoanRemittanceRequest $request): JsonResponse
    {
        $source = $this->buildMonthSource($request);
        $agency = $request->filled('agency') ? $request->validated('agency') : null;
        $report = (new LoanRemittanceBuilder($source, $agency))->build($this->isDetailedFor($request));
        $this->buildAudit($request, self::REFERENCE_FORMATS['loans'], $source->getMonthKey())->recordViews($report['employees'], $this->listLoanAuditFields($agency));

        return response()->json(['loan_remittance' => $report]);
    }

    public function showBir1601c(ShowGovernmentMonthReportRequest $request): JsonResponse
    {
        return response()->json(['bir_1601c' => (new Bir1601cWorksheetBuilder($this->buildMonthSource($request)))->build()]);
    }

    public function showBir2316(ShowBir2316Request $request): JsonResponse
    {
        $year = (int) $request->validated('year');
        $employeeIds = $request->filled('employee_ids') ? array_map('intval', $request->validated('employee_ids')) : null;
        $report = (new Bir2316Builder($year, $employeeIds))->build($this->isDetailedFor($request));
        $this->buildAudit($request, self::REFERENCE_FORMATS['bir_2316'], $year)->recordViews($report['employees'], self::AUDITED_FIELDS['tin']);

        return response()->json(['bir_2316' => $report]);
    }

    public function showAlphalist(ShowGovernmentYearReportRequest $request): JsonResponse
    {
        $year = (int) $request->validated('year');
        $isDetailed = $this->isDetailedFor($request);
        $report = (new AlphalistBuilder($year))->build($isDetailed);
        $listedRows = $isDetailed ? array_merge(...array_column($report['schedules'], 'employees')) : null;
        $this->buildAudit($request, self::REFERENCE_FORMATS['alphalist'], $year)->recordViews($listedRows, self::AUDITED_FIELDS['tin']);

        return response()->json(['alphalist' => $report]);
    }

    private function buildMonthSource(ShowGovernmentMonthReportRequest $request): PayrollMonthSource
    {
        return new PayrollMonthSource((int) $request->validated('year'), (int) $request->validated('month'));
    }

    // the accountant gets totals and the tie-out; per-employee rows and clear ids are for the hr roles
    private function isDetailedFor(Request $request): bool
    {
        return $request->user()->hasAnyRole(Role::HR_ROLES);
    }

    private function buildAudit(Request $request, string $referenceFormat, string|int $reference): GovernmentReportAudit
    {
        return new GovernmentReportAudit($request, sprintf($referenceFormat, $reference));
    }

    /** @return list<string> */
    private function listLoanAuditFields(?string $agency): array
    {
        return match ($agency) {
            StatutoryTableVersion::AGENCY_SSS => self::AUDITED_FIELDS['sss'],
            StatutoryTableVersion::AGENCY_PAGIBIG => self::AUDITED_FIELDS['pagibig'],
            default => [...self::AUDITED_FIELDS['sss'], ...self::AUDITED_FIELDS['pagibig']],
        };
    }
}
