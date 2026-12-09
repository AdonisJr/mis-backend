<?php

namespace App\Support;

use App\Http\Controllers\GovernmentCollectionController;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Checks a collection against a claim whose lines are already locked and loaded; the server never auto-picks lines. */
class GovernmentCollectionAllocator
{
    public function __construct(private readonly GovernmentClaim $claim) {}

    /**
     * @param  Collection<int, int>  $lineIds
     * @return Collection<int, GovernmentClaimLine>
     */
    public function pickLines(Collection $lineIds, BigDecimal $amount): Collection
    {
        $openTotal = $this->claim->calculateOpenTotal();

        if ($amount->isGreaterThan($openTotal)) {
            throw ValidationException::withMessages(['amount' => sprintf(GovernmentCollectionController::OVER_CAP_MESSAGE_FORMAT, AccountBalanceCalculator::formatAmount($openTotal))]);
        }

        $pickedLines = $this->resolveOpenLines($lineIds);
        $pickedTotal = PaymentAllocation::sumAmounts($pickedLines->pluck('claimed_amount'));

        if (! $amount->isEqualTo($pickedTotal)) {
            throw ValidationException::withMessages(['amount' => sprintf(GovernmentCollectionController::AMOUNT_MISMATCH_MESSAGE_FORMAT, AccountBalanceCalculator::formatAmount($pickedTotal))]);
        }

        return $pickedLines;
    }

    /**
     * @param  Collection<int, int>  $lineIds
     * @return Collection<int, GovernmentClaimLine>
     */
    private function resolveOpenLines(Collection $lineIds): Collection
    {
        $openLinesById = $this->claim->lines->filter(fn (GovernmentClaimLine $line) => $line->isOpen())->keyBy('id');

        return $lineIds->values()->map(function (int $lineId, int $position) use ($openLinesById) {
            $line = $openLinesById->get($lineId);

            if ($line === null) {
                throw ValidationException::withMessages(['line_ids.'.$position => GovernmentCollectionController::LINE_NOT_OPEN_MESSAGE]);
            }

            return $line;
        });
    }
}
