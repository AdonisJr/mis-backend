<?php

namespace App\Http\Controllers;

use App\Http\Requests\CarryOverLeaveRequest;
use App\Support\LeaveCarryOverRunner;
use Illuminate\Http\JsonResponse;

class LeaveCarryOverController extends Controller
{
    public function carryOverYear(CarryOverLeaveRequest $request): JsonResponse
    {
        $fromYear = (int) $request->validated('from_year');
        $counts = (new LeaveCarryOverRunner($fromYear))->carryOver($request->user());

        return response()->json([
            'from_year' => $fromYear,
            'to_year' => $fromYear + 1,
            'carried_count' => $counts['carried'],
            'forfeited_count' => $counts['forfeited'],
            'skipped_count' => $counts['skipped'],
        ]);
    }
}
