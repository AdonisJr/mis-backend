<?php

namespace App\Http\Requests;

use App\Models\Position;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class UpdatePositionRequest extends StorePositionRequest
{
    protected function buildSameTitleQuery(): Builder
    {
        return parent::buildSameTitleQuery()->whereKeyNot($this->route('id'));
    }

    // an inactive department the position already sits in stays selectable
    protected function buildDepartmentScope(QueryBuilder $departmentQuery): void
    {
        $currentDepartmentId = Position::whereKey($this->route('id'))->value('department_id');

        $departmentQuery->where(fn ($scope) => $scope->where('is_active', true)->orWhere('id', $currentDepartmentId));
    }
}
