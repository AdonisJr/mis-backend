<?php

namespace Tests\Feature;

use App\Http\Requests\StoreLeaveRequestRequest;
use App\Models\Employee;
use App\Models\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveEligibilityTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildFilingPayload(LeaveType $leaveType, array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-23', 'reason' => 'Family matter', ...$overrides];
    }

    public function test_a_type_for_the_other_sex_is_refused(): void
    {
        $femaleType = $this->createLeaveType(['eligible_sex' => 'female']);

        $this->fileLeave($this->buildFilingPayload($femaleType))->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_type_id' => sprintf(LeaveType::SEX_MESSAGE, 'female')]);
    }

    public function test_a_type_limited_to_some_employment_types_refuses_the_others(): void
    {
        $regularOnly = $this->createLeaveType(['eligible_employment_types' => ['regular']]);
        $this->employee->forceFill(['employment_type' => 'contractual'])->save();

        $this->fileLeave($this->buildFilingPayload($regularOnly))->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_type_id' => LeaveType::EMPLOYMENT_TYPE_MESSAGE]);

        $this->employee->forceFill(['employment_type' => 'regular'])->save();
        $this->prepareBalance($this->employee, $regularOnly)->create();
        $this->fileLeave($this->buildFilingPayload($regularOnly))->assertCreated();
    }

    public function test_the_service_months_are_counted_to_the_start_date_inclusively(): void
    {
        $this->travelToManila('2021-01-10 12:00:00');
        $serviceType = $this->createLeaveType(['min_service_months' => 12]);
        $this->prepareBalance($this->employee, $serviceType)->create(['year' => 2021]);

        $this->fileLeave($this->buildFilingPayload($serviceType, ['start_date' => '2021-01-14', 'end_date' => '2021-01-14']))->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_type_id' => sprintf(LeaveType::SERVICE_MESSAGE, 12)]);
        $this->fileLeave($this->buildFilingPayload($serviceType, ['start_date' => '2021-01-15', 'end_date' => '2021-01-15']))->assertCreated();
    }

    public function test_an_employee_without_a_hire_date_has_no_service(): void
    {
        $this->employee = $this->createScheduledEmployee(['hire_date' => null]);
        $serviceType = $this->createLeaveType(['is_paid' => false, 'min_service_months' => 12]);
        $freeType = $this->createLeaveType(['is_paid' => false, 'min_service_months' => 0]);

        $this->fileLeave($this->buildFilingPayload($serviceType))->assertUnprocessable()->assertJsonValidationErrors(['leave_type_id']);
        $this->fileLeave($this->buildFilingPayload($freeType))->assertCreated();
    }

    public function test_a_type_that_needs_confirmation_needs_the_flag_on_the_request(): void
    {
        $confirmedType = $this->createLeaveType(['is_paid' => false, 'requires_confirmation' => true]);

        $this->fileLeave($this->buildFilingPayload($confirmedType))->assertUnprocessable()
            ->assertJsonValidationErrors(['is_confirmed' => StoreLeaveRequestRequest::CONFIRMATION_MESSAGE]);
        $this->fileLeave($this->buildFilingPayload($confirmedType, ['is_confirmed' => false]))->assertUnprocessable()->assertJsonValidationErrors(['is_confirmed']);
        $this->fileLeave($this->buildFilingPayload($confirmedType, ['is_confirmed' => true]))->assertCreated()->assertJsonPath('leave_request.is_confirmed', true);
    }

    public function test_an_inactive_type_cannot_be_filed(): void
    {
        $inactiveType = $this->createLeaveType(['is_active' => false]);

        $this->fileLeave($this->buildFilingPayload($inactiveType))->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_type_id' => StoreLeaveRequestRequest::INACTIVE_TYPE_MESSAGE]);
    }
}
