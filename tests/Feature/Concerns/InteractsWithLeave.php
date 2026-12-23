<?php

namespace Tests\Feature\Concerns;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use Database\Factories\LeaveBalanceFactory;
use Illuminate\Testing\TestResponse;

trait InteractsWithLeave
{
    use InteractsWithTimekeeping;

    private const LEAVE_TYPES_URL = self::HR_URL.'/leave-types';

    private const LEAVE_BALANCES_URL = self::HR_URL.'/leave-balances';

    private const LEAVE_REQUESTS_URL = self::HR_URL.'/leave-requests';

    private const LEAVE_CALENDAR_URL = self::HR_URL.'/leave-calendar';

    private const LEAVE_TYPE_KEYS = [
        'id', 'code', 'name', 'is_paid', 'is_cash_convertible', 'is_half_day_allowed', 'requires_confirmation', 'eligible_sex', 'eligible_employment_types',
        'min_service_months', 'accrual_method', 'accrual_days', 'accrual_cap_days', 'accrual_starts_on', 'accrued_through',
        'is_carry_over_allowed', 'carry_over_max_days', 'carry_over_expiry_months', 'max_days_per_request', 'is_active', 'is_statutory',
        'is_used', 'created_at', 'updated_at',
    ];

    private const LEAVE_TYPE_REF_KEYS = ['id', 'code', 'name', 'is_paid', 'max_days_per_request'];

    private const BALANCE_KEYS = ['id', 'leave_type', 'year', 'carried_in', 'accrued', 'adjusted', 'used', 'carried_out', 'expired', 'available', 'pending', 'updated_at'];

    private const BALANCE_DETAIL_KEYS = [...self::BALANCE_KEYS, 'employee', 'entries'];

    private const ENTRY_KEYS = ['id', 'entry_type', 'entry_key', 'amount', 'reason', 'leave_request_id', 'actor', 'created_at'];

    private const LEAVE_REQUEST_KEYS = [
        'id', 'employee', 'leave_type', 'start_date', 'end_date', 'half_day_portion', 'days', 'days_by_year', 'is_confirmed', 'reason', 'status',
        'requested_by', 'decided_by', 'decided_at', 'cancelled_by', 'cancelled_at', 'can_decide', 'can_cancel', 'created_at', 'updated_at',
    ];

    private const LEAVE_REQUEST_DETAIL_KEYS = [...self::LEAVE_REQUEST_KEYS, 'events'];

    private const CALENDAR_ENTRY_KEYS = ['leave_request_id', 'employee', 'leave_type', 'half_day_portion'];

    /**
     * @param  array<string, mixed>  $fields
     */
    private function createLeaveType(array $fields = []): LeaveType
    {
        return LeaveType::factory()->create($fields);
    }

    // a test picks the year with ->create(['year' => 2031]); the factory keeps this helper at 2 arguments
    private function prepareBalance(Employee $employee, LeaveType $leaveType): LeaveBalanceFactory
    {
        return LeaveBalance::factory()->for($employee)->for($leaveType)->withAccrued('10.00')->state(['year' => 2030]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fileLeave(array $payload): TestResponse
    {
        return $this->actAsHr()->postJson(self::LEAVE_REQUESTS_URL, $payload);
    }

    private function approveLeave(int $leaveRequestId): TestResponse
    {
        return $this->actAsAdmin()->putJson(self::LEAVE_REQUESTS_URL.'/'.$leaveRequestId.'/approve');
    }
}
