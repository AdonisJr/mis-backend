<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class ShowOwnLeaveBalancesRequest extends ShowEmployeeLeaveBalancesRequest
{
    use ResolvesSelfServiceEmployee;
}
