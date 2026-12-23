<?php

namespace Tests\Feature;

use App\Http\Controllers\LeaveTypeController;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StoreLeaveTypeRequest;
use App\Http\Requests\UpdateLeaveTypeRequest;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveTypeCrudTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildTypePayload(array $overrides = []): array
    {
        return [
            'code' => 'cto',
            'name' => 'Compensatory Time Off',
            'is_paid' => true,
            'is_half_day_allowed' => true,
            'requires_confirmation' => false,
            'eligible_sex' => null,
            'eligible_employment_types' => [],
            'min_service_months' => 0,
            'accrual_method' => 'monthly',
            'accrual_days' => '1.25',
            'accrual_cap_days' => null,
            'is_carry_over_allowed' => false,
            'carry_over_max_days' => null,
            'carry_over_expiry_months' => null,
            'max_days_per_request' => null,
            ...$overrides,
        ];
    }

    private function postType(array $overrides = []): int
    {
        return $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $this->buildTypePayload($overrides))->assertCreated()->json('leave_type.id');
    }

    public function test_list_returns_the_keys_in_name_order_and_the_nine_seeded_rows(): void
    {
        $this->createLeaveType(['name' => 'A Order Leave']);

        $listResponse = $this->actAsHr()->getJson(self::LEAVE_TYPES_URL)->assertOk();

        $leaveTypes = collect($listResponse->json('leave_types'));
        $this->assertSame(['leave_types'], array_keys($listResponse->json()));
        $this->assertSame(self::LEAVE_TYPE_KEYS, array_keys($leaveTypes->first()));
        $this->assertSame(['A Order Leave', 'Leave Without Pay'], $leaveTypes->take(2)->pluck('name')->all());
        $this->assertCount(10, $leaveTypes);
        $sil = $leaveTypes->firstWhere('code', 'SIL');
        $this->assertSame(['Service Incentive Leave', true, true, 12, 'yearly', '5.00', null, true, false, null], [
            $sil['name'], $sil['is_paid'], $sil['is_half_day_allowed'], $sil['min_service_months'], $sil['accrual_method'], $sil['accrual_days'],
            $sil['max_days_per_request'], $sil['is_statutory'], $sil['is_used'], $sil['accrued_through'],
        ]);
        $this->assertSame(['105.00', 'female'], [$leaveTypes->firstWhere('code', 'ML')['max_days_per_request'], $leaveTypes->firstWhere('code', 'ML')['eligible_sex']]);
    }

    public function test_the_cash_convertible_flag_is_stored_and_kept_when_omitted(): void
    {
        $withFlag = $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $this->buildTypePayload(['is_cash_convertible' => true]))->assertCreated();
        $typeId = $withFlag->json('leave_type.id');

        $withFlag->assertJsonPath('leave_type.is_cash_convertible', true);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$typeId, $this->buildTypePayload(['name' => 'Renamed Leave']))->assertOk()->assertJsonPath('leave_type.is_cash_convertible', true);
        $this->assertTrue(LeaveType::findOrFail($typeId)->is_cash_convertible);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$typeId, $this->buildTypePayload(['is_cash_convertible' => false]))->assertOk()->assertJsonPath('leave_type.is_cash_convertible', false);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$typeId, $this->buildTypePayload(['is_cash_convertible' => 'maybe']))->assertUnprocessable()->assertJsonValidationErrors(['is_cash_convertible']);
        $this->assertFalse($this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $this->buildTypePayload(['code' => 'CTO2', 'name' => 'Another Leave']))->assertCreated()->json('leave_type.is_cash_convertible'));
    }

    public function test_list_filters_by_status_and_search(): void
    {
        $this->createLeaveType(['code' => 'FLT901', 'name' => 'Birthday Leave']);
        $this->createLeaveType(['code' => 'FLT902', 'name' => 'Dormant Leave', 'is_active' => false]);

        $inactive = $this->actAsHr()->getJson(self::LEAVE_TYPES_URL.'?status=inactive')->assertOk()->json('leave_types');
        $searched = $this->actAsHr()->getJson(self::LEAVE_TYPES_URL.'?search=birthday')->assertOk()->json('leave_types');
        $byCode = $this->actAsHr()->getJson(self::LEAVE_TYPES_URL.'?search=flt90')->assertOk()->json('leave_types');

        $this->assertSame(['Dormant Leave'], array_column($inactive, 'name'));
        $this->assertSame(['Birthday Leave'], array_column($searched, 'name'));
        $this->assertCount(2, $byCode);
        $this->actAsHr()->getJson(self::LEAVE_TYPES_URL.'?status=gone')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_show_returns_one_type_and_an_unknown_id_is_404(): void
    {
        $leaveType = $this->createLeaveType();

        $showResponse = $this->actAsHr()->getJson(self::LEAVE_TYPES_URL.'/'.$leaveType->id)->assertOk();

        $this->assertSame(self::LEAVE_TYPE_KEYS, array_keys($showResponse->json('leave_type')));
        $this->assertSame($leaveType->code, $showResponse->json('leave_type.code'));
        $this->actAsHr()->getJson(self::LEAVE_TYPES_URL.'/'.self::MISSING_ID)->assertNotFound();
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.self::MISSING_ID, $this->buildTypePayload())->assertNotFound();
    }

    public function test_create_returns_201_and_stores_the_code_upper_cased(): void
    {
        $createResponse = $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $this->buildTypePayload(['code' => ' cto_1 ', 'eligible_employment_types' => ['regular', 'part_time'], 'min_service_months' => '6']))->assertCreated();

        $leaveType = $createResponse->json('leave_type');
        $this->assertSame(self::LEAVE_TYPE_KEYS, array_keys($leaveType));
        $this->assertSame(['CTO_1', ['regular', 'part_time'], 6, 'monthly', '1.25', '2030-09-20', null, true, false, false], [
            $leaveType['code'], $leaveType['eligible_employment_types'], $leaveType['min_service_months'], $leaveType['accrual_method'], $leaveType['accrual_days'],
            $leaveType['accrual_starts_on'], $leaveType['accrued_through'], $leaveType['is_active'], $leaveType['is_statutory'], $leaveType['is_used'],
        ]);
    }

    public function test_create_rejects_invalid_fields_on_the_exact_key(): void
    {
        $invalidPayloads = [
            ['code', ['code' => 'a-b']],
            ['code', ['code' => str_repeat('A', 21)]],
            ['code', ['code' => '']],
            ['name', ['name' => '']],
            ['name', ['name' => str_repeat('A', 101)]],
            ['accrual_method', ['accrual_method' => 'weekly']],
            ['accrual_days', ['accrual_days' => '0']],
            ['accrual_days', ['accrual_days' => '1.005']],
            ['accrual_days', ['accrual_days' => '367']],
            ['accrual_days', ['accrual_days' => null]],
            ['eligible_sex', ['eligible_sex' => 'other']],
            ['eligible_employment_types.0', ['eligible_employment_types' => ['regular', 'regular']]],
            ['eligible_employment_types.0', ['eligible_employment_types' => ['volunteer']]],
            ['min_service_months', ['min_service_months' => '601']],
            ['carry_over_expiry_months', ['is_carry_over_allowed' => true, 'carry_over_expiry_months' => '13']],
            ['carry_over_max_days', ['is_carry_over_allowed' => true, 'carry_over_max_days' => '0']],
            ['is_paid', ['is_paid' => 'maybe']],
        ];

        foreach ($invalidPayloads as [$errorKey, $overrides]) {
            $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $this->buildTypePayload($overrides))->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }
    }

    public function test_code_and_name_are_unique_ignoring_case_and_an_update_keeps_its_own(): void
    {
        $leaveTypeId = $this->postType();

        $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $this->buildTypePayload(['code' => 'CTO', 'name' => 'Other']))
            ->assertUnprocessable()->assertJsonValidationErrors(['code' => StoreDepartmentRequest::CODE_TAKEN_MESSAGE]);
        $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $this->buildTypePayload(['code' => 'OTHER', 'name' => 'compensatory time off']))
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => StoreDepartmentRequest::NAME_TAKEN_MESSAGE]);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveTypeId, $this->buildTypePayload(['code' => 'sil']))
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveTypeId, $this->buildTypePayload(['name' => 'Sick Leave']))
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveTypeId, $this->buildTypePayload(['code' => 'Cto']))->assertOk();
    }

    public function test_an_unpaid_type_or_a_per_request_limit_cannot_accrue_or_carry_over(): void
    {
        $unpaidPayload = $this->buildTypePayload(['code' => 'UNP', 'name' => 'Unpaid', 'is_paid' => false]);
        $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $unpaidPayload)->assertUnprocessable()
            ->assertJsonValidationErrors(['accrual_method' => StoreLeaveTypeRequest::UNPAID_RULES_MESSAGE]);
        $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, [...$unpaidPayload, 'accrual_method' => 'none', 'accrual_days' => null, 'is_carry_over_allowed' => true])->assertUnprocessable()
            ->assertJsonValidationErrors(['is_carry_over_allowed' => StoreLeaveTypeRequest::UNPAID_RULES_MESSAGE]);

        $limitedPayload = $this->buildTypePayload(['code' => 'LIM', 'name' => 'Limited', 'max_days_per_request' => '3']);
        $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, $limitedPayload)->assertUnprocessable()
            ->assertJsonValidationErrors(['accrual_method' => StoreLeaveTypeRequest::PER_REQUEST_RULES_MESSAGE]);
        $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, [...$limitedPayload, 'accrual_method' => 'none', 'accrual_days' => null, 'is_carry_over_allowed' => true])->assertUnprocessable()
            ->assertJsonValidationErrors(['is_carry_over_allowed' => StoreLeaveTypeRequest::PER_REQUEST_RULES_MESSAGE]);

        foreach (['0', '367', '1.005'] as $badLimit) {
            $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, [...$limitedPayload, 'accrual_method' => 'none', 'accrual_days' => null, 'max_days_per_request' => $badLimit])
                ->assertUnprocessable()->assertJsonValidationErrors(['max_days_per_request']);
        }

        $this->actAsHr()->postJson(self::LEAVE_TYPES_URL, [...$limitedPayload, 'accrual_method' => 'none', 'accrual_days' => null])->assertCreated()
            ->assertJsonPath('leave_type.max_days_per_request', '3.00');
    }

    public function test_a_statutory_type_keeps_its_code_but_its_rules_can_change(): void
    {
        $vl = LeaveType::where('code', 'VL')->first();
        $payload = $this->buildTypePayload(['code' => 'VL', 'name' => 'Vacation Leave', 'accrual_method' => 'monthly', 'accrual_days' => '1.25']);

        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$vl->id, [...$payload, 'code' => 'VAC'])->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => UpdateLeaveTypeRequest::STATUTORY_CODE_MESSAGE]);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$vl->id, [...$payload, 'name' => 'Vacation Leave Days'])->assertOk()
            ->assertJsonPath('leave_type.name', 'Vacation Leave Days')
            ->assertJsonPath('leave_type.accrual_days', '1.25')
            ->assertJsonPath('leave_type.is_statutory', true);
    }

    public function test_a_type_can_be_deactivated_and_reactivated(): void
    {
        $leaveType = $this->createLeaveType();

        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveType->id.'/deactivate')->assertOk()->assertJsonPath('leave_type.is_active', false);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveType->id.'/reactivate')->assertOk()->assertJsonPath('leave_type.is_active', true);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.self::MISSING_ID.'/deactivate')->assertNotFound();
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.self::MISSING_ID.'/reactivate')->assertNotFound();
    }

    public function test_a_statutory_type_cannot_be_deactivated_or_deleted(): void
    {
        $sil = LeaveType::where('code', 'SIL')->first();
        $lockedBody = ['message' => LeaveTypeController::STATUTORY_LOCKED_MESSAGE];

        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$sil->id.'/deactivate')->assertUnprocessable()->assertExactJson($lockedBody);
        $this->actAsHr()->deleteJson(self::LEAVE_TYPES_URL.'/'.$sil->id)->assertUnprocessable()->assertExactJson($lockedBody);
        $this->assertTrue($sil->fresh()->is_active);
    }

    public function test_a_used_type_cannot_be_deleted_but_an_unused_one_can(): void
    {
        $usedType = $this->createLeaveType();
        LeaveRequest::factory()->create(['leave_type_id' => $usedType->id]);
        $balanceType = $this->createLeaveType();
        LeaveBalance::factory()->create(['leave_type_id' => $balanceType->id]);
        $unusedType = $this->createLeaveType();

        $this->actAsHr()->deleteJson(self::LEAVE_TYPES_URL.'/'.$usedType->id)->assertUnprocessable()->assertExactJson(['message' => LeaveTypeController::USED_DELETE_MESSAGE]);
        $this->actAsHr()->deleteJson(self::LEAVE_TYPES_URL.'/'.$balanceType->id)->assertUnprocessable();
        $this->actAsHr()->getJson(self::LEAVE_TYPES_URL.'/'.$usedType->id)->assertJsonPath('leave_type.is_used', true);
        $this->actAsHr()->deleteJson(self::LEAVE_TYPES_URL.'/'.$unusedType->id)->assertNoContent();
        $this->actAsHr()->deleteJson(self::LEAVE_TYPES_URL.'/'.self::MISSING_ID)->assertNotFound();
        $this->assertDatabaseMissing('leave_types', ['id' => $unusedType->id]);
    }

    public function test_the_paid_setting_and_the_limit_kind_cannot_change_once_the_type_is_used(): void
    {
        $paidType = $this->createLeaveType(['code' => 'USEDP', 'name' => 'Used Paid']);
        $limitedType = $this->createLeaveType(['code' => 'USEDL', 'name' => 'Used Limited', 'max_days_per_request' => '3.00']);
        LeaveRequest::factory()->create(['leave_type_id' => $paidType->id]);
        LeaveRequest::factory()->create(['leave_type_id' => $limitedType->id]);
        $paidPayload = $this->buildTypePayload(['code' => 'USEDP', 'name' => 'Used Paid', 'accrual_method' => 'none', 'accrual_days' => null]);
        $limitedPayload = [...$paidPayload, 'code' => 'USEDL', 'name' => 'Used Limited', 'max_days_per_request' => '3.00'];

        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$paidType->id, [...$paidPayload, 'is_paid' => false])->assertUnprocessable()
            ->assertJsonValidationErrors(['is_paid' => UpdateLeaveTypeRequest::USED_KIND_MESSAGE]);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$paidType->id, [...$paidPayload, 'max_days_per_request' => '3.00'])->assertUnprocessable()
            ->assertJsonValidationErrors(['max_days_per_request' => UpdateLeaveTypeRequest::USED_KIND_MESSAGE]);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$limitedType->id, [...$limitedPayload, 'max_days_per_request' => null])->assertUnprocessable()
            ->assertJsonValidationErrors(['max_days_per_request' => UpdateLeaveTypeRequest::USED_KIND_MESSAGE]);
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$limitedType->id, [...$limitedPayload, 'max_days_per_request' => '5.00'])->assertOk()
            ->assertJsonPath('leave_type.max_days_per_request', '5.00');
    }

    public function test_the_accrual_start_moves_with_the_accrual_rule_not_with_a_rename(): void
    {
        $leaveTypeId = $this->postType();
        $leaveType = LeaveType::findOrFail($leaveTypeId);
        $this->assertSame('2030-09-20', $leaveType->accrual_starts_on->toDateString());

        $leaveType->forceFill(['accrual_starts_on' => '2030-01-01'])->save();
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveTypeId, $this->buildTypePayload(['name' => 'Renamed Time Off']))->assertOk()
            ->assertJsonPath('leave_type.accrual_starts_on', '2030-01-01');
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveTypeId, $this->buildTypePayload(['name' => 'Renamed Time Off', 'accrual_days' => '2']))->assertOk()
            ->assertJsonPath('leave_type.accrual_starts_on', '2030-09-20');

        $leaveType->forceFill(['accrual_starts_on' => '2030-01-01'])->save();
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveTypeId.'/deactivate')->assertOk();
        $this->actAsHr()->putJson(self::LEAVE_TYPES_URL.'/'.$leaveTypeId.'/reactivate')->assertOk()->assertJsonPath('leave_type.accrual_starts_on', '2030-09-20');
    }
}
