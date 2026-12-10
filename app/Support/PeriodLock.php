<?php

namespace App\Support;

use App\Models\AccountingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Refuses a journal date that falls in a closed accounting month. */
class PeriodLock
{
    public const CLOSED_MESSAGE_FORMAT = 'The accounting period %s is closed.';

    public const ENTRY_DATE_KEY = 'entry_date';

    public const REVERSAL_DATE_KEY = 'date';

    public static function buildClosedMessage(string $date): string
    {
        return sprintf(self::CLOSED_MESSAGE_FORMAT, CarbonImmutable::parse($date)->format(AccountingPeriod::LABEL_FORMAT));
    }

    public static function rejectClosedDate(string $date, string $errorKey): void
    {
        if (! AccountingPeriod::isClosedOn($date)) {
            return;
        }

        throw ValidationException::withMessages([$errorKey => self::buildClosedMessage($date)]);
    }
}
