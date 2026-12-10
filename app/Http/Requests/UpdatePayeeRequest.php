<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder;

class UpdatePayeeRequest extends StorePayeeRequest
{
    protected function buildSameNameQuery(): Builder
    {
        return parent::buildSameNameQuery()->whereKeyNot($this->route('id'));
    }
}
