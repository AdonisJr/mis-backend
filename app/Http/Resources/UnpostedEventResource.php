<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\Assessment;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\DisbursementVoucher;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Support\AccountBalanceCalculator;
use App\Support\PayrollEntryBuilder;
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
        $isStudentRecord = $record instanceof Assessment || $record instanceof Payment || $record instanceof GovernmentClaimLine;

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

    private function resolveAmount(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): string
    {
        return match ($record::class) {
            DisbursementVoucher::class => AccountBalanceCalculator::formatAmount($record->calculateGrossAmount()),
            Payment::class => $record->amount,
            PayrollRun::class => AccountBalanceCalculator::formatAmount(PayrollEntryBuilder::calculateDebitTotal($record)),
            PayrollPayment::class => $record->amount,
            CashierCloseout::class => (string) BigDecimal::of($record->over_short)->abs()->toScale(self::MONEY_SCALE),
            BankDeposit::class => $record->amount,
            GovernmentCollection::class => $record->amount,
            GovernmentClaimLine::class => $record->claimed_amount,
            default => $record->net_total,
        };
    }
}
