<?php

namespace App\Http\Requests\Concerns;

use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\TimeCorrection;
use App\Support\TimekeepingDecisionAccess;

trait AuthorizesTimekeepingDecision
{
    use RefusesWithMessage;

    abstract protected function findTimekeepingRequest(): TimeCorrection|OvertimeRequest|LeaveRequest;

    // the lookup runs in authorize(), which runs before the rules, so a missing row is a 404 before any permission check
    public function authorize(): bool
    {
        return (new TimekeepingDecisionAccess($this->user()))->canDecide($this->findTimekeepingRequest());
    }

    protected function resolveNotPermittedMessage(): string
    {
        return (new TimekeepingDecisionAccess($this->user()))->resolveRefusalMessage($this->findTimekeepingRequest());
    }
}
