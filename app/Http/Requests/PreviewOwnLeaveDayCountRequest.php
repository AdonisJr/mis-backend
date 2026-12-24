<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class PreviewOwnLeaveDayCountRequest extends PreviewLeaveDayCountRequest
{
    use ResolvesSelfServiceEmployee;
}
