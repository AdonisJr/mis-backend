<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListHolidaysRequest;
use App\Http\Requests\StoreHolidayRequest;
use App\Http\Requests\UpdateHolidayRequest;
use App\Http\Resources\HolidayResource;
use App\Models\Holiday;
use App\Models\PayPeriod;
use App\Support\PayPeriodGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class HolidayController extends Controller
{
    public function listHolidays(ListHolidaysRequest $request): JsonResponse
    {
        $holidays = Holiday::query()
            ->whereYear('date', $request->resolveYear())
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->validated('type')))
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        return response()->json(['holidays' => HolidayResource::collection($holidays)]);
    }

    public function createHoliday(StoreHolidayRequest $request): JsonResponse
    {
        $holiday = DB::transaction(fn () => $this->createWithinLock($request), Holiday::TRANSACTION_ATTEMPTS);

        return response()->json(['holiday' => HolidayResource::make($holiday)], Response::HTTP_CREATED);
    }

    public function updateHoliday(UpdateHolidayRequest $request, int $id): JsonResponse
    {
        Holiday::findOrFail($id);
        $holiday = DB::transaction(fn () => $this->updateWithinLock($request, $id), Holiday::TRANSACTION_ATTEMPTS);

        return response()->json(['holiday' => HolidayResource::make($holiday)]);
    }

    public function deleteHoliday(int $id): Response
    {
        Holiday::findOrFail($id);
        DB::transaction(fn () => $this->deleteWithinLock($id), Holiday::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    private function createWithinLock(StoreHolidayRequest $request): Holiday
    {
        $holiday = $this->saveHoliday(new Holiday, $request);
        $this->reshiftOpenPayDates($holiday->date->toDateString());

        return $holiday;
    }

    private function updateWithinLock(UpdateHolidayRequest $request, int $id): Holiday
    {
        $holiday = Holiday::lockForUpdate()->findOrFail($id);
        $oldDate = $holiday->date->toDateString();
        $this->saveHoliday($holiday, $request);
        $this->reshiftOpenPayDates($oldDate);
        $this->reshiftOpenPayDates($holiday->date->toDateString());

        return $holiday;
    }

    private function deleteWithinLock(int $id): void
    {
        $holiday = Holiday::lockForUpdate()->findOrFail($id);
        $holiday->delete();
        $this->reshiftOpenPayDates($holiday->date->toDateString());
    }

    private function saveHoliday(Holiday $holiday, StoreHolidayRequest $request): Holiday
    {
        try {
            $holiday->fill($request->validated())->save();
        } catch (UniqueConstraintViolationException) {
            // another request took the date between the request check and this write; the unique index is the final guard
            throw ValidationException::withMessages(['date' => StoreHolidayRequest::DATE_TAKEN_MESSAGE]);
        }

        return $holiday;
    }

    // an open period whose pay date or end date touches the holiday date re-resolves its pay date; periods in payroll never move
    private function reshiftOpenPayDates(string $date): void
    {
        $affectedPeriods = PayPeriod::with('paySchedule')
            ->where('status', PayPeriod::STATUS_OPEN)
            ->whereDate('pay_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->lockForUpdate()
            ->get();

        foreach ($affectedPeriods as $period) {
            $period->pay_date = (new PayPeriodGenerator($period->paySchedule))->resolvePayDate($period->end_date);
            $period->save();
        }
    }
}
