<?php

namespace Tests\Feature;

use App\Http\Requests\CarryOverLeaveRequest;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Support\LeaveAccrualRunner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveCarryOverTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private const CARRY_OVER_URL = self::LEAVE_BALANCES_URL.'/carry-over';

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        LeaveType::where('is_statutory', true)->update(['is_active' => false]);
        $this->setUpTimekeeping();
        $this->employee = Employee::factory()->create();
    }

    private function postCarryOver(int $fromYear = 2030): TestResponse
    {
        return $this->actAsHr()->postJson(self::CARRY_OVER_URL, ['from_year' => $fromYear]);
    }

    private function createOldBalance(LeaveType $leaveType, string $accrued): LeaveBalance
    {
        return $this->prepareBalance($this->employee, $leaveType)->withAccrued($accrued)->create(['year' => 2030]);
    }

    /** @return list<array{string, string, string|null}> */
    private function listEntries(): array
    {
        return LeaveBalanceEntry::orderBy('id')->get()->map(fn (LeaveBalanceEntry $entry) => [$entry->entry_type, $entry->amount, $entry->entry_key])->all();
    }

    public function test_carried_days_are_capped_and_the_rest_is_forfeited(): void
    {
        $this->travelToManila('2031-01-05 12:00:00');
        $leaveType = LeaveType::factory()->carryOver('5.00')->create();
        $oldBalance = $this->createOldBalance($leaveType, '7.00');

        $this->postCarryOver()->assertOk()->assertExactJson(['from_year' => 2030, 'to_year' => 2031, 'carried_count' => 1, 'forfeited_count' => 1, 'skipped_count' => 0]);

        $newBalance = LeaveBalance::where('year', 2031)->firstOrFail();
        $this->assertSame(['5.00', '5.00', '2.00', '0.00'], [$newBalance->carried_in, $oldBalance->fresh()->carried_out, $oldBalance->fresh()->expired, (string) $oldBalance->fresh()->findAvailable()]);
        $this->assertSame([['carry_out', '-5.00', 'carry_out'], ['expiry', '-2.00', 'carry_forfeit'], ['carry_in', '5.00', 'carry_in']], $this->listEntries());
        $this->assertSame($this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'/'.$newBalance->id)->json('leave_balance.entries.0.actor.id'), LeaveBalanceEntry::where('entry_type', 'carry_in')->value('user_id'));
    }

    public function test_a_type_that_does_not_carry_over_forfeits_everything(): void
    {
        $this->travelToManila('2031-01-05 12:00:00');
        $leaveType = $this->createLeaveType();
        $oldBalance = $this->createOldBalance($leaveType, '7.00');

        $this->postCarryOver()->assertOk()->assertJsonPath('carried_count', 0)->assertJsonPath('forfeited_count', 1);

        $this->assertSame(['0.00', '7.00'], [$oldBalance->fresh()->carried_out, $oldBalance->fresh()->expired]);
        $this->assertSame(1, LeaveBalance::count());
        $this->assertSame([['carry_out', '0.00', 'carry_out'], ['expiry', '-7.00', 'carry_forfeit']], $this->listEntries());
    }

    public function test_an_empty_balance_still_gets_its_markers_and_counts_nothing(): void
    {
        $this->travelToManila('2031-01-05 12:00:00');
        $leaveType = LeaveType::factory()->carryOver()->create();
        $this->createOldBalance($leaveType, '0.00');

        $this->postCarryOver()->assertOk()->assertJsonPath('carried_count', 0)->assertJsonPath('forfeited_count', 0)->assertJsonPath('skipped_count', 0);

        $this->assertSame([['carry_out', '0.00', 'carry_out'], ['expiry', '0.00', 'carry_forfeit']], $this->listEntries());
        $this->assertSame(0, LeaveBalance::where('year', 2031)->count());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->travelToManila('2031-01-05 12:00:00');
        $this->createOldBalance(LeaveType::factory()->carryOver('5.00')->create(), '7.00');
        $this->postCarryOver()->assertOk();
        $entriesAfterFirstRun = $this->listEntries();

        $this->postCarryOver()->assertOk()->assertExactJson(['from_year' => 2030, 'to_year' => 2031, 'carried_count' => 0, 'forfeited_count' => 0, 'skipped_count' => 0]);

        $this->assertSame($entriesAfterFirstRun, $this->listEntries());
        $this->assertSame('5.00', LeaveBalance::where('year', 2031)->value('carried_in'));
    }

    public function test_a_balance_with_a_pending_request_is_skipped_until_the_request_is_decided(): void
    {
        $this->travelToManila('2031-01-05 12:00:00');
        $leaveType = LeaveType::factory()->carryOver('5.00')->create();
        $this->createOldBalance($leaveType, '7.00');
        $pendingRequest = LeaveRequest::factory()->create(['employee_id' => $this->employee->id, 'leave_type_id' => $leaveType->id, 'start_date' => '2030-12-30', 'end_date' => '2031-01-02', 'days' => '2.00', 'days_by_year' => [2030 => '1.00', 2031 => '1.00']]);

        $this->postCarryOver()->assertOk()->assertJsonPath('skipped_count', 1)->assertJsonPath('carried_count', 0);
        $this->assertSame(0, LeaveBalanceEntry::count());

        $pendingRequest->forceFill(['status' => LeaveRequest::STATUS_REJECTED])->save();

        $this->postCarryOver()->assertOk()->assertJsonPath('skipped_count', 0)->assertJsonPath('carried_count', 1);
        $this->assertSame(3, LeaveBalanceEntry::count());
    }

    public function test_the_year_must_have_ended_and_be_valid(): void
    {
        $this->postCarryOver(2030)->assertUnprocessable()->assertJsonValidationErrors(['from_year' => CarryOverLeaveRequest::YEAR_NOT_ENDED_MESSAGE]);
        $this->postCarryOver(2031)->assertUnprocessable()->assertJsonValidationErrors(['from_year']);

        foreach ([1999, 2101, 'abc', null] as $badYear) {
            $this->actAsHr()->postJson(self::CARRY_OVER_URL, ['from_year' => $badYear])->assertUnprocessable()->assertJsonValidationErrors(['from_year']);
        }

        $this->actAsHr()->postJson(self::CARRY_OVER_URL, [])->assertUnprocessable()->assertJsonValidationErrors(['from_year']);
    }

    public function test_carried_days_expire_on_the_expiry_date_and_only_the_unused_part(): void
    {
        $leaveType = LeaveType::factory()->carryOver()->create(['carry_over_expiry_months' => 3]);
        $balance = LeaveBalance::factory()->create(['employee_id' => $this->employee->id, 'leave_type_id' => $leaveType->id, 'year' => 2031, 'carried_in' => '5.00', 'used' => '2.00']);

        $this->assertSame(0, (new LeaveAccrualRunner(CarbonImmutable::parse('2031-03-31')))->run()['expired']);
        $this->assertSame(0, LeaveBalanceEntry::count());
        $this->assertSame(1, (new LeaveAccrualRunner(CarbonImmutable::parse('2031-04-01')))->run()['expired']);
        $this->assertSame(0, (new LeaveAccrualRunner(CarbonImmutable::parse('2031-04-02')))->run()['expired']);

        $this->assertSame([['expiry', '-3.00', 'carry_expiry']], $this->listEntries());
        $this->assertSame(['3.00', '0.00'], [$balance->fresh()->expired, (string) $balance->fresh()->findAvailable()]);
    }
}
