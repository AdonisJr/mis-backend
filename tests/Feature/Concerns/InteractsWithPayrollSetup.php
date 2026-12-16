<?php

namespace Tests\Feature\Concerns;

use App\Models\Employee;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use App\Support\HolidayCalendar;
use Carbon\CarbonInterface;
use Illuminate\Testing\TestResponse;

trait InteractsWithPayrollSetup
{
    use InteractsWithHr;

    private const PAY_SCHEDULES_URL = self::HR_URL.'/pay-schedules';

    private const PAY_PERIODS_URL = self::HR_URL.'/pay-periods';

    private const PAY_ITEM_TYPES_URL = self::HR_URL.'/pay-item-types';

    private const ACCOUNT_OPTIONS_URL = self::HR_URL.'/account-options';

    private const RECURRING_ITEMS_URL = self::HR_URL.'/recurring-items';

    private const LOANS_URL = self::HR_URL.'/loans';

    private const SCHEDULE_KEYS = ['id', 'name', 'frequency', 'first_cutoff_end_day', 'pay_weekday', 'is_active', 'is_default', 'is_used', 'has_periods', 'created_at', 'updated_at'];

    private const PERIOD_KEYS = ['id', 'pay_schedule_id', 'start_date', 'end_date', 'pay_date', 'cutoff_index', 'status', 'created_at'];

    private const ASSIGNMENT_KEYS = ['id', 'pay_schedule', 'effective_from', 'created_at'];

    private const PAY_ITEM_TYPE_KEYS = [
        'id', 'kind', 'code', 'name', 'taxable', 'is_thirteenth_month_basic', 'is_sss_base', 'is_philhealth_base', 'is_pagibig_base',
        'account', 'is_system', 'is_used', 'is_loan_eligible', 'created_at', 'updated_at',
    ];

    private const RECURRING_ITEM_KEYS = ['id', 'employee_id', 'pay_item_type', 'amount', 'amount_basis', 'start_date', 'end_date', 'cutoff', 'is_locked', 'min_end_date', 'created_at', 'updated_at'];

    private const LOAN_KEYS = [
        'id', 'employee_id', 'pay_item_type', 'principal', 'amortization', 'start_date', 'number_of_payments', 'remaining_payments',
        'balance', 'status', 'is_editable', 'cancelled_at', 'created_at', 'updated_at',
    ];

    private const LOAN_DETAIL_KEYS = [...self::LOAN_KEYS, 'schedule', 'payments'];

    private const LOAN_PAYMENT_KEYS = ['id', 'amount', 'source', 'reason', 'pay_period', 'payroll_reference', 'paid_on', 'recorded_by', 'created_at'];

    private function findSeededSchedule(): PaySchedule
    {
        return PaySchedule::findDefault();
    }

    private function createAssignedEmployee(PaySchedule $schedule): Employee
    {
        $employee = Employee::factory()->create();
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => $schedule->id, 'effective_from' => '2020-01-01']);

        return $employee;
    }

    private function generatePeriods(PaySchedule $schedule, int $year): TestResponse
    {
        return $this->withToken($this->hrToken)->postJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id.'/periods', ['year' => $year]);
    }

    private function findPeriod(PaySchedule $schedule, string $startDate): PayPeriod
    {
        return $schedule->periods()->whereDate('start_date', $startDate)->firstOrFail();
    }

    /** @param list<string> $holidayDates */
    private function swapHolidays(array $holidayDates): void
    {
        $this->app->instance(HolidayCalendar::class, new class($holidayDates) extends HolidayCalendar
        {
            /** @param list<string> $holidayDates */
            public function __construct(private readonly array $holidayDates) {}

            public function isHoliday(CarbonInterface $date): bool
            {
                return in_array($date->toDateString(), $this->holidayDates, true);
            }
        });
    }
}
