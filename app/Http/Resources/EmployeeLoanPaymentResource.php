<?php

namespace App\Http\Resources;

use App\Models\EmployeeLoanPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeLoanPayment
 */
class EmployeeLoanPaymentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'source' => $this->source,
            'reason' => $this->reason,
            'pay_period' => $this->payPeriod ? [
                'id' => $this->payPeriod->id,
                'start_date' => $this->payPeriod->start_date->toDateString(),
                'end_date' => $this->payPeriod->end_date->toDateString(),
            ] : null,
            'payroll_reference' => $this->payroll_reference,
            'paid_on' => $this->paid_on->toDateString(),
            'recorded_by' => $this->recordedBy ? ['id' => $this->recordedBy->id, 'name' => $this->recordedBy->name] : null,
            'created_at' => $this->created_at,
        ];
    }
}
