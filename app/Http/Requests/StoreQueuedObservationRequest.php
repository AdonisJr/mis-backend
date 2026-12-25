<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class StoreQueuedObservationRequest extends StoreClassroomObservationRequest
{
    use ResolvesSelfServiceEmployee;
}
