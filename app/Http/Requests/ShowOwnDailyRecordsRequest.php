<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class ShowOwnDailyRecordsRequest extends ListDailyRecordsRequest
{
    use ResolvesSelfServiceEmployee;
}
