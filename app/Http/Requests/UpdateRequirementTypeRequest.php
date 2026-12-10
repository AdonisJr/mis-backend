<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder;

class UpdateRequirementTypeRequest extends StoreRequirementTypeRequest
{
    protected function buildSameNameQuery(): Builder
    {
        return parent::buildSameNameQuery()->whereKeyNot($this->route('id'));
    }

    protected function buildSameCodeQuery(): Builder
    {
        return parent::buildSameCodeQuery()->whereKeyNot($this->route('id'));
    }
}
