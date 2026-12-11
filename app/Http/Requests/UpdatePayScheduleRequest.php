<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder;

class UpdatePayScheduleRequest extends StorePayScheduleRequest
{
    protected function buildSameNameQuery(): Builder
    {
        return parent::buildSameNameQuery()->whereKeyNot($this->route('id'));
    }
}
