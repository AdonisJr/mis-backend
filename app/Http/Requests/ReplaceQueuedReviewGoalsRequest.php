<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class ReplaceQueuedReviewGoalsRequest extends ReplacePerformanceReviewGoalsRequest
{
    use ResolvesSelfServiceEmployee;
}
