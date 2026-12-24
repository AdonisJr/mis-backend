<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class SelfProfileTest extends TestCase
{
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const PAY_KEYS = ['pay_basis', 'current_rate', 'payment_method', 'bank_name', 'bank_account_no', 'rfid', 'user'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_profile_has_the_exact_keys_masked_ids_and_no_pay_keys(): void
    {
        $employeeUser = $this->createSelfServiceUser(['tin' => self::TIN, 'sss_no' => self::SSS_NO, 'pagibig_mid' => self::PAGIBIG_MID, 'philhealth_no' => self::PHILHEALTH_NO]);

        $profileResponse = $this->actAsUser($employeeUser)->getJson(self::ME_URL.'/profile')->assertOk();

        $profile = $profileResponse->json('profile');
        $this->assertSame(['profile'], array_keys($profileResponse->json()));
        $this->assertSame(self::PROFILE_KEYS, array_keys($profile));
        $this->assertCount(27, $profile);
        $this->assertSame(self::MASKED_TIN, $profile['tin']);
        $this->assertNotSame(self::SSS_NO, $profile['sss_no']);
        $this->assertNotSame(self::PAGIBIG_MID, $profile['pagibig_mid']);
        $this->assertSame([], array_intersect(self::PAY_KEYS, array_keys($profile)));
        $this->assertFalse($profile['is_department_head']);
        $this->assertFalse($profile['has_pending_change_request']);
    }

    public function test_department_head_and_pending_request_flags(): void
    {
        $headUser = $this->createSelfServiceUser();
        $headEmployee = $headUser->employee;
        Department::factory()->create(['head_employee_id' => $headEmployee->id]);
        EmployeeChangeRequest::factory()->create(['employee_id' => $headEmployee->id]);

        $this->actAsUser($headUser)->getJson(self::ME_URL.'/profile')
            ->assertOk()
            ->assertJsonPath('profile.is_department_head', true)
            ->assertJsonPath('profile.has_pending_change_request', true);
    }

    public function test_profile_is_only_the_callers_record(): void
    {
        $otherEmployee = Employee::factory()->create(['last_name' => 'Someone Else']);
        $employeeUser = $this->createSelfServiceUser(['last_name' => 'Mine']);

        $this->actAsUser($employeeUser)->getJson(self::ME_URL.'/profile')
            ->assertOk()
            ->assertJsonPath('profile.id', $employeeUser->employee->id)
            ->assertJsonPath('profile.last_name', 'Mine')
            ->assertJsonMissing(['id' => $otherEmployee->id, 'last_name' => 'Someone Else']);
    }
}
