<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class EmployeeAuditLogTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private function createLog(Employee $employee, string $action, string $createdAt): EmployeeAuditLog
    {
        $auditLog = EmployeeAuditLog::create([
            'employee_id' => $employee->id,
            'actor_user_id' => User::factory()->create()->id,
            'action' => $action,
            'changed_fields' => ['tin'],
            'ip_address' => '127.0.0.1',
        ]);
        $auditLog->forceFill(['created_at' => $createdAt])->save();

        return $auditLog;
    }

    public function test_admin_lists_all_logs_paginated_with_keys_and_filters(): void
    {
        $employee = Employee::factory()->create();
        $otherEmployee = Employee::factory()->create();

        foreach (range(1, 16) as $dayNumber) {
            $this->createLog($employee, EmployeeAuditLog::ACTION_REVEAL, '2026-12-'.str_pad($dayNumber, 2, '0', STR_PAD_LEFT).' 08:00:00');
        }

        $this->createLog($otherEmployee, EmployeeAuditLog::ACTION_CREATE, '2026-11-01 08:00:00');
        $adminToken = $this->createHrAdminToken();

        $listResponse = $this->withToken($adminToken)->getJson(self::AUDIT_LOGS_URL)
            ->assertOk()
            ->assertJsonCount(15, 'audit_logs')
            ->assertJsonPath('meta.total', 17)
            ->assertJsonPath('meta.last_page', 2);

        $this->assertSame(self::AUDIT_LOG_KEYS, array_keys($listResponse->json('audit_logs.0')));
        $this->assertSame(['id', 'employee_no', 'first_name', 'last_name'], array_keys($listResponse->json('audit_logs.0.employee')));
        $this->assertSame(['id', 'name'], array_keys($listResponse->json('audit_logs.0.actor')));
        $this->assertSame(['tin'], $listResponse->json('audit_logs.0.changed_fields'));
        $this->withToken($adminToken)->getJson(self::AUDIT_LOGS_URL.'?action=create')->assertJsonPath('meta.total', 1);
        $this->withToken($adminToken)->getJson(self::AUDIT_LOGS_URL.'?employee_id='.$otherEmployee->id)->assertJsonPath('meta.total', 1);
        $this->withToken($adminToken)->getJson(self::AUDIT_LOGS_URL.'?page=2')->assertJsonCount(2, 'audit_logs');
        $this->withToken($adminToken)->getJson(self::AUDIT_LOGS_URL.'?action=delete')->assertUnprocessable()->assertJsonValidationErrors('action');
    }

    public function test_hr_lists_one_employees_logs_newest_first(): void
    {
        $employee = Employee::factory()->create();
        $olderLog = $this->createLog($employee, EmployeeAuditLog::ACTION_UPDATE, '2026-12-01 08:00:00');
        $newerLog = $this->createLog($employee, EmployeeAuditLog::ACTION_REVEAL, '2026-12-05 08:00:00');
        $this->createLog(Employee::factory()->create(), EmployeeAuditLog::ACTION_REVEAL, '2026-12-09 08:00:00');
        $hrToken = $this->createHrToken();

        $this->withToken($hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/audit-logs')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('audit_logs.0.id', $newerLog->id)
            ->assertJsonPath('audit_logs.1.id', $olderLog->id);
        $this->withToken($hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/audit-logs?action=update')->assertJsonPath('meta.total', 1);
        $this->withToken($hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/audit-logs')->assertNotFound();
    }

    public function test_an_invalid_action_filter_is_refused(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->createHrToken())->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/audit-logs?action=delete')->assertUnprocessable()->assertJsonValidationErrors('action');
    }
}
