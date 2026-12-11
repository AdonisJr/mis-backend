<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class EmployeeLoanDetailResource extends EmployeeLoanResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'schedule' => $this->buildSchedule(),
            'payments' => EmployeeLoanPaymentResource::collection($this->payments),
        ];
    }
}
