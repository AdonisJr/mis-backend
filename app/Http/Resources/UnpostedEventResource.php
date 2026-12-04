<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\Assessment;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\Payment;
use App\Support\UnpostedEventFinder;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Wraps one hydrated event array from UnpostedEventFinder. */
class UnpostedEventResource extends JsonResource
{
    use BuildsAssessmentSummaries;

    private const MONEY_SCALE = 2;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $record = $this->resource['record'];
        $isStudentRecord = $record instanceof Assessment || $record instanceof Payment;

        return [
            'type' => $this->resource['type'],
            'source_id' => $record->id,
            'date' => $this->resource['date'],
            'student' => $isStudentRecord ? $this->buildStudentSummary($record->student) : null,
            'amount' => $this->resolveAmount($record),
            'reason' => $this->resource['reason'],
            'reason_message' => UnpostedEventFinder::REASON_MESSAGES[$this->resource['reason']],
        ];
    }

    private function resolveAmount(Assessment|Payment|CashierCloseout|BankDeposit $record): string
    {
        return match ($record::class) {
            Payment::class => $record->amount,
            CashierCloseout::class => (string) BigDecimal::of($record->over_short)->abs()->toScale(self::MONEY_SCALE),
            BankDeposit::class => $record->amount,
            default => $record->net_total,
        };
    }
}
