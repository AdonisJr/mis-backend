<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use Illuminate\Http\Request;

/** Writes append-only audit rows for one employee, or for none (a payroll register view); `changed_fields` holds names, never values. */
class EmployeeAuditTrail
{
    public function __construct(
        private readonly Request $request,
        private readonly ?Employee $employee,
    ) {}

    /**
     * @param  list<string>  $fieldNames
     */
    public function record(string $action, array $fieldNames): EmployeeAuditLog
    {
        return EmployeeAuditLog::create([
            'employee_id' => $this->employee?->id,
            'actor_user_id' => $this->request->user()->id,
            'action' => $action,
            'changed_fields' => array_values($fieldNames),
            'ip_address' => $this->request->ip(),
        ]);
    }
}
