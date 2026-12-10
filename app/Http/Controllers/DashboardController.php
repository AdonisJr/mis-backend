<?php

namespace App\Http\Controllers;

use App\Support\AccountingDashboardBuilder;
use App\Support\AttendanceDashboardBuilder;
use App\Support\CollectionsDashboardBuilder;
use App\Support\EnrollmentDashboardBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function showAttendance(Request $request): JsonResponse
    {
        return response()->json(['attendance' => (new AttendanceDashboardBuilder($request->user(), today()->toDateString()))->build()]);
    }

    public function showEnrollment(): JsonResponse
    {
        return response()->json(['enrollment' => (new EnrollmentDashboardBuilder(today()->toDateString()))->build()]);
    }

    public function showCollections(Request $request): JsonResponse
    {
        return response()->json(['collections' => (new CollectionsDashboardBuilder($request->user(), today()->toDateString()))->build()]);
    }

    public function showAccounting(): JsonResponse
    {
        return response()->json(['accounting' => (new AccountingDashboardBuilder(today()->toDateString()))->build()]);
    }
}
