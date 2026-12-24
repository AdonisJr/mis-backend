<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class StoreOwnLeaveRequestRequest extends StoreLeaveRequestRequest
{
    use ResolvesSelfServiceEmployee {
        prepareForValidation as mergeOwnEmployeeId;
    }

    protected function prepareForValidation(): void
    {
        $this->mergeOwnEmployeeId();
        // an employee never confirms an HR-only leave type for themselves
        $this->merge(['is_confirmed' => false]);
    }
}
