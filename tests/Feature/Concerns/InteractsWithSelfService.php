<?php

namespace Tests\Feature\Concerns;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;

trait InteractsWithSelfService
{
    use InteractsWithTimekeeping;

    private const ME_URL = '/api/mis/me';

    private const NO_EMPLOYEE_BODY = ['message' => 'No HR record is linked to your login. Ask HR to link one.'];

    private const PASSWORD_GATE_BODY = ['message' => 'Change your password first.'];

    private const PROFILE_KEYS = [
        'id', 'employee_no', 'last_name', 'first_name', 'middle_name', 'suffix', 'department', 'position', 'employment_type', 'employment_status', 'hire_date',
        'regularization_date', 'sex', 'birth_date', 'civil_status', 'address', 'contact', 'personal_email', 'emergency_contact_name', 'emergency_contact_relationship',
        'emergency_contact_number', 'tin', 'sss_no', 'philhealth_no', 'pagibig_mid', 'is_department_head', 'has_pending_change_request',
    ];

    private const CHANGE_REQUEST_KEYS = [
        'id', 'employee', 'requested_values', 'current_values', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'cancelled_at', 'can_decide', 'can_cancel',
        'created_at', 'updated_at',
    ];

    private const CHANGE_REQUEST_DETAIL_KEYS = [...self::CHANGE_REQUEST_KEYS, 'events'];

    private const NOTIFICATION_KEYS = ['id', 'kind', 'title', 'body', 'subject_id', 'status', 'read_at', 'created_at'];

    // an employee-role login with a linked, scheduled employee record
    /** @param  array<string, mixed>  $employeeFields */
    private function createSelfServiceUser(array $employeeFields = []): User
    {
        $user = User::factory()->employee()->create();
        $this->createScheduledEmployee([...$employeeFields, 'user_id' => $user->id]);

        return $user;
    }

    private function createSelfToken(User $user): string
    {
        return $this->createTokenFor($user);
    }

    // a login whose only role is employee and who heads the subject's department
    private function createEmployeeHeadUser(Employee $subject): User
    {
        $headUser = User::factory()->employee()->create();
        $headEmployee = Employee::factory()->linkedTo($headUser)->create();
        $department = Department::factory()->create(['head_employee_id' => $headEmployee->id]);
        $subject->forceFill(['department_id' => $department->id])->save();

        return $headUser;
    }
}
