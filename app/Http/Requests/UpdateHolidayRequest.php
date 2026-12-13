<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder;

class UpdateHolidayRequest extends StoreHolidayRequest
{
    protected function buildSameDateQuery(): Builder
    {
        return parent::buildSameDateQuery()->whereKeyNot($this->route('id'));
    }
}
