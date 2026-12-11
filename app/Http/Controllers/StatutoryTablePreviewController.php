<?php

namespace App\Http\Controllers;

use App\Http\Requests\PreviewStatutoryContributionsRequest;
use App\Support\StatutoryPreviewBuilder;
use Illuminate\Http\JsonResponse;

class StatutoryTablePreviewController extends Controller
{
    public function previewContributions(PreviewStatutoryContributionsRequest $request): JsonResponse
    {
        $previewBuilder = new StatutoryPreviewBuilder(
            (string) $request->validated('monthly_basic_salary'),
            $request->resolvePayDate(),
            $request->resolveFrequency(),
        );

        return response()->json(['preview' => $previewBuilder->build()]);
    }
}
