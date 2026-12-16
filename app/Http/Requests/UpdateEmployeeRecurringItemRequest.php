<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use Illuminate\Validation\Validator;

class UpdateEmployeeRecurringItemRequest extends StoreEmployeeRecurringItemRequest
{
    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [...parent::after(), fn (Validator $validator) => $this->rejectEndDateBeforeLock($validator)];
    }

    protected function resolveEmployee(): ?Employee
    {
        return EmployeeRecurringItem::find((int) $this->route('id'))?->employee;
    }

    // a change of any other locked column is a state refusal that the controller makes under the lock
    private function rejectEndDateBeforeLock(Validator $validator): void
    {
        $item = EmployeeRecurringItem::find((int) $this->route('id'));

        if ($item === null || $validator->errors()->isNotEmpty()) {
            return;
        }

        $lockError = $item->findLockError($this->validated());

        if (isset($lockError['errors']['end_date'])) {
            $validator->errors()->add('end_date', $lockError['message']);
        }
    }
}
