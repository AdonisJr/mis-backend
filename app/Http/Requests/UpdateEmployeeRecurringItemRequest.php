<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\EmployeeRecurringItem;

class UpdateEmployeeRecurringItemRequest extends StoreEmployeeRecurringItemRequest
{
    protected function resolveEmployee(): ?Employee
    {
        return EmployeeRecurringItem::find((int) $this->route('id'))?->employee;
    }
}
