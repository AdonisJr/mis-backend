<?php

namespace App\Http\Requests;

use App\Models\EmploymentContract;
use Illuminate\Database\Query\Builder as QueryBuilder;

class UpdateEmploymentContractRequest extends StoreEmploymentContractRequest
{
    protected function buildFilePresence(): string
    {
        return 'nullable';
    }

    // an inactive position the contract already carries stays selectable
    protected function buildPositionScope(QueryBuilder $positionQuery): void
    {
        $currentPositionId = EmploymentContract::whereKey($this->route('id'))->value('position_id');

        $positionQuery->where(fn ($scope) => $scope->where('is_active', true)->orWhere('id', $currentPositionId));
    }
}
