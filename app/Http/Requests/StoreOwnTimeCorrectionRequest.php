<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class StoreOwnTimeCorrectionRequest extends StoreTimeCorrectionRequest
{
    use ResolvesSelfServiceEmployee;
}
