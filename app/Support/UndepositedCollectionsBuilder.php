<?php

namespace App\Support;

use App\Models\CashierCloseout;
use Illuminate\Support\Collection;

/** Verified closeouts that still hold cash or checks not yet deposited. */
class UndepositedCollectionsBuilder
{
    private const MONEY_SCALE = 2;

    /** @return array{closeouts: Collection<int, CashierCloseout>, undeposited_total: string} */
    public static function build(): array
    {
        $closeouts = CashierCloseout::verified()
            ->where('is_fully_deposited', false)
            ->with(CashierCloseout::ROW_RELATIONS)
            ->orderBy('business_date')
            ->orderBy('id')
            ->get();
        $remainingAmounts = $closeouts->map(fn (CashierCloseout $closeout) => (string) $closeout->calculateRemainingAmount());

        return ['closeouts' => $closeouts, 'undeposited_total' => (string) PaymentAllocation::sumAmounts($remainingAmounts)->toScale(self::MONEY_SCALE)];
    }
}
