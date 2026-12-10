<?php

namespace App\Http\Requests;

use App\Models\DisbursementVoucher;

class UpdateDisbursementVoucherRequest extends StoreDisbursementVoucherRequest
{
    protected function canKeepPayee(int $payeeId): bool
    {
        // an explicit cast: MySQL and Postgres drivers can return string ids
        return (int) DisbursementVoucher::whereKey($this->route('id'))->value('payee_id') === $payeeId;
    }
}
