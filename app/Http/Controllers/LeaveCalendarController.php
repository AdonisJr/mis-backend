<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShowLeaveCalendarRequest;
use App\Http\Resources\LeaveCalendarEntryResource;
use App\Support\LeaveCalendarBuilder;
use Illuminate\Http\JsonResponse;

class LeaveCalendarController extends Controller
{
    public function showCalendar(ShowLeaveCalendarRequest $request): JsonResponse
    {
        $dateFrom = $request->findDateFrom();
        $dateTo = $request->findDateTo();
        $departmentId = $request->filled('department_id') ? (int) $request->validated('department_id') : null;
        $calendarDays = (new LeaveCalendarBuilder($dateFrom, $dateTo, $departmentId))->build();

        return response()->json([
            'date_from' => $dateFrom->toDateString(),
            'date_to' => $dateTo->toDateString(),
            'days' => array_map(fn (array $calendarDay) => [
                'date' => $calendarDay['date'],
                'entries' => LeaveCalendarEntryResource::collection($calendarDay['entries']),
            ], $calendarDays),
        ]);
    }
}
