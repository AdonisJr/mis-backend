<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShowBenefitCoverageGapRequest;
use App\Http\Requests\ShowBenefitEnrollmentReportRequest;
use App\Http\Requests\ShowBenefitPremiumSummaryRequest;
use App\Models\BenefitPlan;
use App\Support\BenefitCoverageGapBuilder;
use App\Support\BenefitEnrollmentReportBuilder;
use App\Support\BenefitPremiumSummaryBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class BenefitReportController extends Controller
{
    public function showEnrollmentReport(ShowBenefitEnrollmentReportRequest $request): JsonResponse
    {
        $plan = BenefitPlan::with(BenefitPlan::DETAIL_RELATIONS)->findOrFail($request->validated('benefit_plan_id'));
        $asOf = CarbonImmutable::parse($request->validated('as_of') ?? today()->toDateString());

        return response()->json(['benefit_enrollment_report' => (new BenefitEnrollmentReportBuilder($plan))->build($asOf)]);
    }

    public function showPremiumSummary(ShowBenefitPremiumSummaryRequest $request): JsonResponse
    {
        $builder = new BenefitPremiumSummaryBuilder((int) $request->validated('year'), (int) $request->validated('month'));

        return response()->json(['benefit_premium_summary' => $builder->build()]);
    }

    public function showCoverageGaps(ShowBenefitCoverageGapRequest $request): JsonResponse
    {
        $plan = BenefitPlan::findOrFail($request->validated('benefit_plan_id'));

        return response()->json(['benefit_coverage_gaps' => (new BenefitCoverageGapBuilder($plan))->build(CarbonImmutable::today())]);
    }
}
