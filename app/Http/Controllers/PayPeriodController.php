<?php

namespace App\Http\Controllers;

use App\Http\Requests\GeneratePayPeriodsRequest;
use App\Http\Requests\ListPayPeriodsRequest;
use App\Http\Resources\PayPeriodResource;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use App\Support\PayPeriodGenerator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PayPeriodController extends Controller
{
    public const INACTIVE_SCHEDULE_MESSAGE = 'An inactive pay schedule cannot generate periods.';

    public const HAS_RUN_MESSAGE = 'The pay period has a payroll run and cannot be deleted.';

    public const NOT_OPEN_MESSAGE = 'Only an open pay period can be deleted.';

    public function listPeriods(ListPayPeriodsRequest $request, int $id): JsonResponse
    {
        $schedule = PaySchedule::findOrFail($id);
        $periods = $schedule->periods()
            ->whereYear('end_date', $request->resolveYear())
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        return response()->json(['pay_periods' => PayPeriodResource::collection($periods)]);
    }

    public function generatePeriods(GeneratePayPeriodsRequest $request, int $id): JsonResponse
    {
        PaySchedule::findOrFail($id);

        return DB::transaction(fn () => $this->generateWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    public function deletePeriod(int $id): Response|JsonResponse
    {
        PayPeriod::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    private function generateWithinLock(GeneratePayPeriodsRequest $request, int $id): JsonResponse
    {
        $schedule = PaySchedule::lockForUpdate()->findOrFail($id);

        if (! $schedule->is_active) {
            return response()->json(['message' => self::INACTIVE_SCHEDULE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $year = (int) $request->validated('year');
        $existingPeriods = $schedule->periods()->get();
        $candidates = (new PayPeriodGenerator($schedule))->buildPeriodsForYear($year);
        $newPeriods = array_filter($candidates, fn (array $candidate) => ! $this->isOverlapping($candidate, $existingPeriods));

        foreach ($newPeriods as $newPeriod) {
            $schedule->periods()->create($newPeriod);
        }

        $yearPeriods = $schedule->periods()->whereYear('end_date', $year)->orderBy('start_date')->orderBy('id')->get();

        return response()->json([
            'created_count' => count($newPeriods),
            'skipped_count' => count($candidates) - count($newPeriods),
            'pay_periods' => PayPeriodResource::collection($yearPeriods),
        ]);
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        $period = PayPeriod::lockForUpdate()->findOrFail($id);

        if (! $period->isOpen()) {
            return response()->json(['message' => self::NOT_OPEN_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($period->payrollRuns()->exists()) {
            return response()->json(['message' => self::HAS_RUN_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $period->delete();

        return response()->noContent();
    }

    /**
     * @param  array{start_date: string, end_date: string}  $candidate
     * @param  Collection<int, PayPeriod>  $existingPeriods
     */
    private function isOverlapping(array $candidate, Collection $existingPeriods): bool
    {
        return $existingPeriods->contains(
            fn (PayPeriod $period) => $candidate['start_date'] <= $period->end_date->toDateString() && $candidate['end_date'] >= $period->start_date->toDateString(),
        );
    }
}
