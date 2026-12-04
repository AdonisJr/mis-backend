<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\CashierCloseout;
use App\Support\CloseoutTotalsCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CashierCloseout */
class CashierCloseoutRowResource extends JsonResource
{
    use BuildsAssessmentSummaries;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cashier' => $this->buildUserSummary($this->cashier),
            'business_date' => $this->business_date->toDateString(),
            'status' => $this->status,
            // a draft has no snapshot, and a live figure would cost a payment query per row
            'expected_cash_check_total' => $this->isClosed() ? (string) CloseoutTotalsCalculator::sumCashAndCheck($this->expected_snapshot) : null,
            'counted_total' => (string) $this->calculateCountedTotal(),
            'over_short' => $this->isClosed() ? $this->over_short : null,
            'remark' => $this->remark,
            'is_changed_after_close' => $this->is_changed_after_close,
            'deposited_total' => $this->deposited_total,
            'remaining_amount' => (string) $this->calculateRemainingAmount(),
            'remaining_cash_amount' => (string) $this->calculateRemainingCashAmount(),
            'remaining_check_amount' => (string) $this->calculateRemainingCheckAmount(),
            'submitted_at' => $this->submitted_at,
            'verified_at' => $this->verified_at,
        ];
    }
}
