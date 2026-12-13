<?php

namespace App\Http\Requests;

use App\Models\LeaveType;
use Illuminate\Validation\Validator;

class UpdateLeaveTypeRequest extends StoreLeaveTypeRequest
{
    public const STATUTORY_CODE_MESSAGE = 'The code of a statutory leave type cannot change.';

    public const USED_KIND_MESSAGE = 'The paid setting and whether a per-request limit applies cannot change once the leave type is used.';

    private ?LeaveType $leaveType = null;

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            ...parent::after(),
            fn (Validator $validator) => $this->rejectStatutoryCodeChange($validator),
            fn (Validator $validator) => $this->rejectUsedKindChange($validator),
        ];
    }

    protected function findOwnId(): ?int
    {
        return (int) $this->route('id');
    }

    // a missing row is left to the controller, which answers 404 after validation
    private function findLeaveType(): ?LeaveType
    {
        return $this->leaveType ??= LeaveType::find($this->route('id'));
    }

    private function rejectStatutoryCodeChange(Validator $validator): void
    {
        $leaveType = $this->findLeaveType();

        if ($validator->errors()->has('code') || $leaveType === null || ! $leaveType->is_statutory) {
            return;
        }

        if ($this->input('code') !== $leaveType->code) {
            $validator->errors()->add('code', self::STATUTORY_CODE_MESSAGE);
        }
    }

    private function rejectUsedKindChange(Validator $validator): void
    {
        $leaveType = $this->findLeaveType();

        if ($validator->errors()->isNotEmpty() || $leaveType === null || ! $leaveType->isUsed()) {
            return;
        }

        if ($this->boolean('is_paid') !== $leaveType->is_paid) {
            $validator->errors()->add('is_paid', self::USED_KIND_MESSAGE);
        }

        if (($this->input('max_days_per_request') === null) !== ($leaveType->max_days_per_request === null)) {
            $validator->errors()->add('max_days_per_request', self::USED_KIND_MESSAGE);
        }
    }
}
