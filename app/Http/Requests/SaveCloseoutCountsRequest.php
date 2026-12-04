<?php

namespace App\Http\Requests;

use App\Models\CashierCloseoutDenomination;
use Illuminate\Contracts\Validation\ValidationRule;

class SaveCloseoutCountsRequest extends ShowMyCloseoutDayRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'denominations' => ['present', 'array:'.implode(',', CashierCloseoutDenomination::CODES)],
            'denominations.*' => ['integer', 'min:0', 'max:'.CashierCloseoutDenomination::MAX_QUANTITY],
            'counted_check_total' => ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.StorePaymentRequest::AMOUNT_MAX],
        ];
    }
}
