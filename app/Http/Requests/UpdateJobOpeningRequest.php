<?php

namespace App\Http\Requests;

use App\Models\JobOpening;
use Illuminate\Database\Query\Builder as QueryBuilder;

class UpdateJobOpeningRequest extends StoreJobOpeningRequest
{
    protected function buildCatalogScope(QueryBuilder $catalogQuery, string $column): void
    {
        $currentValue = JobOpening::whereKey($this->route('id'))->value($column);

        $catalogQuery->where(fn ($scope) => $scope->where('is_active', true)->orWhere('id', $currentValue));
    }
}
