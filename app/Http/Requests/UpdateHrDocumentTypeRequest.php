<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder;

class UpdateHrDocumentTypeRequest extends StoreHrDocumentTypeRequest
{
    protected function buildSameNameQuery(): Builder
    {
        return parent::buildSameNameQuery()->whereKeyNot($this->route('id'));
    }
}
