<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdjustLeaveBalanceRequest extends FormRequest
{
    public const NO_BALANCE_MESSAGE = 'This leave type has no balance.';

    public const ZERO_AMOUNT_MESSAGE = 'The amount cannot be zero.';

    public const NEGATIVE_MESSAGE = 'The adjustment would make the balance negative.';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'employee_id' => StoreSectionRequest::buildIdRules('required', Employee::class),
            'leave_type_id' => StoreSectionRequest::buildIdRules('required', LeaveType::class),
            'year' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'between:'.ListLeaveBalancesRequest::YEAR_MIN.','.ListLeaveBalancesRequest::YEAR_MAX],
            'amount' => ['bail', 'required', 'numeric', 'decimal:0,2', 'min:-'.StoreLeaveTypeRequest::DAYS_MAX, 'max:'.StoreLeaveTypeRequest::DAYS_MAX],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectTypeWithoutBalance($validator),
            fn (Validator $validator) => $this->rejectZeroAmount($validator),
            fn (Validator $validator) => $this->rejectNegativeResult($validator),
        ];
    }

    private function rejectTypeWithoutBalance(Validator $validator): void
    {
        if ($validator->errors()->has('leave_type_id') || LeaveType::findOrFail($this->input('leave_type_id'))->isBalanceBased()) {
            return;
        }

        $validator->errors()->add('leave_type_id', self::NO_BALANCE_MESSAGE);
    }

    private function rejectZeroAmount(Validator $validator): void
    {
        if ($validator->errors()->has('amount') || ! BigDecimal::of($this->input('amount'))->isZero()) {
            return;
        }

        $validator->errors()->add('amount', self::ZERO_AMOUNT_MESSAGE);
    }

    // pending requests are not counted here; they fail at approval instead; the controller re-checks under the lock
    private function rejectNegativeResult(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $balance = LeaveBalance::where('employee_id', $this->input('employee_id'))
            ->where('leave_type_id', $this->input('leave_type_id'))
            ->where('year', $this->input('year'))
            ->first();
        $available = $balance === null ? BigDecimal::zero() : $balance->findAvailable();

        if ($available->plus($this->input('amount'))->isNegative()) {
            $validator->errors()->add('amount', self::NEGATIVE_MESSAGE);
        }
    }
}
