<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** One audit row per employee a government report lists, written in one transaction; the row holds the report reference and field names, never a value. */
class GovernmentReportAudit
{
    public function __construct(private readonly Request $request, private readonly string $reference) {}

    /**
     * @param  list<array<string, mixed>>|null  $employeeRows  null for a viewer without rows; each row holds employee.id
     * @param  list<string>  $fieldNames
     */
    public function recordViews(?array $employeeRows, array $fieldNames): void
    {
        if ($employeeRows === null || $employeeRows === []) {
            return;
        }

        $employees = Employee::query()->whereKey(array_column(array_column($employeeRows, 'employee'), 'id'))->orderBy('id')->get();

        DB::transaction(function () use ($employees, $fieldNames) {
            foreach ($employees as $employee) {
                (new EmployeeAuditTrail($this->request, $employee))->record(EmployeeAuditLog::ACTION_GOVERNMENT_REPORT, [$this->reference, ...$fieldNames]);
            }
        }, EmployerProfile::TRANSACTION_ATTEMPTS);
    }
}
