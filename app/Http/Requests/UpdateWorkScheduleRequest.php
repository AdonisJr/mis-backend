<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder;

class UpdateWorkScheduleRequest extends StoreWorkScheduleRequest
{
    protected function buildSameNameQuery(): Builder
    {
        return parent::buildSameNameQuery()->whereKeyNot($this->route('id'));
    }
}
