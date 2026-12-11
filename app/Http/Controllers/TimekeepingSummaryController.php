<?php

namespace App\Http\Controllers;

use App\Http\Resources\PayPeriodResource;
use App\Http\Resources\TimekeepingSummaryRowResource;
use App\Models\PayPeriod;
use App\Support\TimekeepingSummaryBuilder;
use Illuminate\Http\JsonResponse;

class TimekeepingSummaryController extends Controller
{
    public function showSummary(int $id): JsonResponse
    {
        $payPeriod = PayPeriod::findOrFail($id);
        $builder = new TimekeepingSummaryBuilder($payPeriod);

        return response()->json([
            'pay_period' => PayPeriodResource::summarise($payPeriod),
            'as_of' => $builder->findAsOf()?->toDateString(),
            'is_locked' => ! $payPeriod->isOpen(),
            'rows' => TimekeepingSummaryRowResource::collection($builder->build()),
        ]);
    }
}
