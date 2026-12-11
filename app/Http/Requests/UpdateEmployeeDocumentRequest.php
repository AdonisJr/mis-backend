<?php

namespace App\Http\Requests;

use App\Models\EmployeeDocument;
use Illuminate\Database\Query\Builder as QueryBuilder;

class UpdateEmployeeDocumentRequest extends StoreEmployeeDocumentRequest
{
    protected function buildFilePresence(): string
    {
        return 'nullable';
    }

    // an inactive type the document already carries stays selectable
    protected function buildTypeScope(QueryBuilder $typeQuery): void
    {
        $currentTypeId = EmployeeDocument::whereKey($this->route('id'))->value('hr_document_type_id');

        $typeQuery->where(fn ($scope) => $scope->where('is_active', true)->orWhere('id', $currentTypeId));
    }
}
