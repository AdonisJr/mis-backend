<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShowMissingRequirementsRequest;
use App\Http\Resources\MissingRequirementRowResource;
use App\Support\MissingRequirementsReportBuilder;
use Illuminate\Http\JsonResponse;

class RequirementReportController extends Controller
{
    public function showMissingRequirements(ShowMissingRequirementsRequest $request): JsonResponse
    {
        $reportBuilder = new MissingRequirementsReportBuilder($request->validated());

        return response()->json([
            'missing_requirements' => [
                'filters' => $reportBuilder->resolveFilters(),
                'rows' => MissingRequirementRowResource::collection($reportBuilder->build()),
            ],
        ]);
    }
}
