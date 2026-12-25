<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;

class SaveQueuedReviewScoresRequest extends SavePerformanceReviewScoresRequest
{
    use ResolvesSelfServiceEmployee;
}
