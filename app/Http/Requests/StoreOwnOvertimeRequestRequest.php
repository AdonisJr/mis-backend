<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class StoreOwnOvertimeRequestRequest extends StoreOvertimeRequestRequest
{
    use ResolvesSelfServiceEmployee;
}
