<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class BankDepositCloseout extends Pivot
{
    protected $table = 'bank_deposit_closeouts';

    public $incrementing = true;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cash_amount' => 'decimal:2',
            'check_amount' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }
}
