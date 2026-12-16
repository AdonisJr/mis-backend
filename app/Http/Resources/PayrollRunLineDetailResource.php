<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/** The line of the review table plus the figures behind it; needs run.payPeriod and items loaded. */
class PayrollRunLineDetailResource extends PayrollRunLineResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $run = $this->run;

        return [
            ...parent::toArray($request),
            'payroll_run' => [
                'id' => $run->id,
                'run_number' => $run->run_number,
                'type' => $run->type,
                'status' => $run->status,
                'pay_date' => $run->pay_date->toDateString(),
                'as_of' => $run->findAsOf()?->toDateString(),
            ],
            'pay_frequency' => $this->pay_frequency,
            'rate' => $this->rate,
            'factor' => $this->factor,
            'daily_rate' => $this->daily_rate,
            'hourly_rate' => $this->hourly_rate,
            'is_minimum_wage_earner' => $this->is_minimum_wage_earner,
            'timekeeping' => $this->only([
                'scheduled_days', 'days_worked', 'days_absent', 'paid_leave_days', 'holidays', 'late_minutes', 'undertime_minutes',
                'overtime_minutes', 'missing_out_days', 'assumed_days', 'carried_days',
            ]),
            'contribution_timings' => $this->contribution_timings,
            'items' => PayrollRunItemResource::collection($this->items),
        ];
    }
}
