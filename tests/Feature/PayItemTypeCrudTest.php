<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountController;
use App\Http\Controllers\PayItemTypeController;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StorePayItemTypeRequest;
use App\Models\Account;
use App\Models\EmployeeRecurringItem;
use App\Models\PayItemType;
use App\Models\PayrollRunAdjustment;
use App\Models\PayrollRunItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class PayItemTypeCrudTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    private function findAccountId(string $code): int
    {
        return Account::where('code', $code)->firstOrFail()->id;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildTypePayload(array $overrides = []): array
    {
        return [
            'kind' => 'earning',
            'code' => 'bonus',
            'name' => 'Bonus',
            'taxable' => 'yes',
            'is_thirteenth_month_basic' => false,
            'is_sss_base' => '0',
            'is_philhealth_base' => false,
            'is_pagibig_base' => false,
            'account_id' => $this->findAccountId('5010'),
            ...$overrides,
        ];
    }

    public function test_list_puts_earnings_first_and_filters_by_kind_and_search(): void
    {
        $listResponse = $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL)->assertOk();

        $this->assertSame(self::PAY_ITEM_TYPE_KEYS, array_keys($listResponse->json('pay_item_types.0')));
        $this->assertSame(['id', 'code', 'name', 'type'], array_keys($listResponse->json('pay_item_types.0.account')));
        $this->assertCount(15, $listResponse->json('pay_item_types'));
        $this->assertSame(['earning', 'deduction'], array_values(array_unique(array_column($listResponse->json('pay_item_types'), 'kind'))));
        $this->assertSame('Adjustment', $listResponse->json('pay_item_types.0.name'));
        $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL.'?kind=deduction')->assertJsonCount(6, 'pay_item_types');
        $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL.'?search=rice')->assertJsonCount(1, 'pay_item_types')->assertJsonPath('pay_item_types.0.code', 'RICE');
        $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL.'?kind=bogus')->assertUnprocessable()->assertJsonValidationErrors('kind');
    }

    public function test_show_returns_the_type_and_404_for_a_missing_id(): void
    {
        $basicType = PayItemType::findByCode('BASIC');

        $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL.'/'.$basicType->id)
            ->assertOk()
            ->assertJsonPath('pay_item_type.code', 'BASIC')
            ->assertJsonPath('pay_item_type.is_system', true)
            ->assertJsonPath('pay_item_type.is_loan_eligible', false)
            ->assertJsonPath('pay_item_type.account.code', '5010');
        $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_create_an_earning_on_an_expense_account_returns_201(): void
    {
        $this->withToken($this->hrToken)
            ->postJson(self::PAY_ITEM_TYPES_URL, $this->buildTypePayload(['code' => ' bonus ', 'is_sss_base' => '1']))
            ->assertCreated()
            ->assertJsonPath('pay_item_type.code', 'BONUS')
            ->assertJsonPath('pay_item_type.is_sss_base', true)
            ->assertJsonPath('pay_item_type.is_system', false)
            ->assertJsonPath('pay_item_type.is_used', false)
            ->assertJsonPath('pay_item_type.account.code', '5010');
        $this->assertDatabaseHas('pay_item_types', ['code' => 'BONUS', 'is_system' => false]);
    }

    public function test_create_a_deduction_on_a_liability_and_on_an_asset_account(): void
    {
        $liabilityPayload = $this->buildTypePayload(['kind' => 'deduction', 'code' => 'UNION', 'name' => 'Union dues', 'account_id' => $this->findAccountId('2120')]);
        $assetPayload = $this->buildTypePayload(['kind' => 'deduction', 'code' => 'UNIFORM', 'name' => 'Uniform plan', 'account_id' => $this->findAccountId('1120')]);

        $this->withToken($this->hrToken)->postJson(self::PAY_ITEM_TYPES_URL, $liabilityPayload)->assertCreated()->assertJsonPath('pay_item_type.account.type', 'liability');
        $this->withToken($this->hrToken)->postJson(self::PAY_ITEM_TYPES_URL, $assetPayload)->assertCreated()->assertJsonPath('pay_item_type.account.type', 'asset');
    }

    public function test_the_account_must_match_the_kind_and_be_active(): void
    {
        $inactiveAccount = Account::factory()->inactive()->create(['type' => 'expense', 'subtype' => 'operating_expense']);

        $this->withToken($this->hrToken)
            ->postJson(self::PAY_ITEM_TYPES_URL, $this->buildTypePayload(['account_id' => $this->findAccountId('1120')]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.account_id.0', StorePayItemTypeRequest::ACCOUNT_TYPE_MESSAGE);
        $this->withToken($this->hrToken)
            ->postJson(self::PAY_ITEM_TYPES_URL, $this->buildTypePayload(['kind' => 'deduction', 'account_id' => $this->findAccountId('5010')]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.account_id.0', StorePayItemTypeRequest::ACCOUNT_TYPE_MESSAGE);
        $this->withToken($this->hrToken)
            ->postJson(self::PAY_ITEM_TYPES_URL, $this->buildTypePayload(['account_id' => $inactiveAccount->id]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.account_id.0', StorePayItemTypeRequest::ACCOUNT_INACTIVE_MESSAGE);

        $this->assertSame(15, PayItemType::count());
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $invalidCases = [
            'missing code' => [['code' => null], 'code'],
            'code with a dash' => [['code' => 'ab-1'], 'code'],
            'long code' => [['code' => str_repeat('A', 21)], 'code'],
            'missing name' => [['name' => null], 'name'],
            'long name' => [['name' => str_repeat('a', 101)], 'name'],
            'bad kind' => [['kind' => 'bonus'], 'kind'],
            'bad taxable' => [['taxable' => 'maybe'], 'taxable'],
            'bad flag' => [['is_sss_base' => 'maybe'], 'is_sss_base'],
            'missing flag' => [['is_pagibig_base' => null], 'is_pagibig_base'],
            'text account' => [['account_id' => 'abc'], 'account_id'],
            'unknown account' => [['account_id' => self::MISSING_ID], 'account_id'],
        ];

        foreach ($invalidCases as $caseName => [$overrides, $errorKey]) {
            $this->withToken($this->hrToken)->postJson(self::PAY_ITEM_TYPES_URL, $this->buildTypePayload($overrides))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
            $this->assertSame(15, PayItemType::count(), $caseName);
        }
    }

    public function test_code_and_name_must_be_unique_ignoring_case(): void
    {
        $this->withToken($this->hrToken)
            ->postJson(self::PAY_ITEM_TYPES_URL, $this->buildTypePayload(['code' => 'rice']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', StoreDepartmentRequest::CODE_TAKEN_MESSAGE);
        $this->withToken($this->hrToken)
            ->postJson(self::PAY_ITEM_TYPES_URL, $this->buildTypePayload(['name' => 'RICE ALLOWANCE']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
        $overtimeType = PayItemType::findByCode('OVERTIME');
        $this->withToken($this->hrToken)
            ->putJson(self::PAY_ITEM_TYPES_URL.'/'.$overtimeType->id, $this->buildTypePayload(['code' => 'OVERTIME', 'name' => 'holiday pay']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_a_system_type_can_change_name_and_flags_but_not_code_or_kind(): void
    {
        $basicType = PayItemType::findByCode('BASIC');
        $basicUrl = self::PAY_ITEM_TYPES_URL.'/'.$basicType->id;
        $keptPayload = ['code' => 'BASIC', 'name' => 'Basic salary', 'is_sss_base' => false, 'taxable' => 'yes'];

        $this->withToken($this->hrToken)->putJson($basicUrl, $this->buildTypePayload($keptPayload))
            ->assertOk()
            ->assertJsonPath('pay_item_type.name', 'Basic salary')
            ->assertJsonPath('pay_item_type.is_sss_base', false)
            ->assertJsonPath('pay_item_type.is_system', true);
        $this->withToken($this->hrToken)->putJson($basicUrl, $this->buildTypePayload([...$keptPayload, 'code' => 'BASE']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', StorePayItemTypeRequest::SYSTEM_FIXED_MESSAGE);
        $this->withToken($this->hrToken)->putJson($basicUrl, $this->buildTypePayload([...$keptPayload, 'kind' => 'deduction', 'account_id' => $this->findAccountId('2120')]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.kind.0', StorePayItemTypeRequest::SYSTEM_FIXED_MESSAGE);

        $this->assertSame('BASIC', $basicType->refresh()->code);
    }

    public function test_the_kind_of_a_used_type_cannot_change(): void
    {
        $usedType = PayItemType::factory()->create();
        EmployeeRecurringItem::factory()->create(['pay_item_type_id' => $usedType->id]);

        $this->withToken($this->hrToken)
            ->putJson(self::PAY_ITEM_TYPES_URL.'/'.$usedType->id, $this->buildTypePayload(['code' => $usedType->code, 'name' => $usedType->name, 'kind' => 'deduction', 'account_id' => $usedType->account_id]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.kind.0', StorePayItemTypeRequest::KIND_USED_MESSAGE);
        $this->withToken($this->hrToken)
            ->putJson(self::PAY_ITEM_TYPES_URL.'/'.$usedType->id, $this->buildTypePayload(['code' => $usedType->code, 'name' => 'Renamed used type', 'account_id' => $usedType->account_id]))
            ->assertOk()
            ->assertJsonPath('pay_item_type.is_used', true);
    }

    public function test_absences_keeps_its_expense_account_on_a_rename_but_cannot_move_to_a_wrong_one(): void
    {
        $absencesType = PayItemType::findByCode('ABSENCES');
        $absencesUrl = self::PAY_ITEM_TYPES_URL.'/'.$absencesType->id;
        $keptPayload = ['kind' => 'deduction', 'code' => 'ABSENCES', 'name' => 'Absent days', 'account_id' => $this->findAccountId('5010')];

        $this->withToken($this->hrToken)->putJson($absencesUrl, $this->buildTypePayload($keptPayload))->assertOk()->assertJsonPath('pay_item_type.account.code', '5010');
        $this->withToken($this->hrToken)->putJson($absencesUrl, $this->buildTypePayload([...$keptPayload, 'account_id' => $this->findAccountId('5020')]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.account_id.0', StorePayItemTypeRequest::ACCOUNT_TYPE_MESSAGE);
    }

    public function test_a_system_type_cannot_be_deleted(): void
    {
        $this->withToken($this->hrToken)->deleteJson(self::PAY_ITEM_TYPES_URL.'/'.PayItemType::findByCode('SSS_LOAN')->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => PayItemTypeController::SYSTEM_DELETE_MESSAGE]);

        $this->assertSame(15, PayItemType::count());
    }

    public function test_a_used_type_cannot_be_deleted_but_an_unused_one_can(): void
    {
        $usedType = PayItemType::factory()->create();
        EmployeeRecurringItem::factory()->create(['pay_item_type_id' => $usedType->id]);
        $unusedType = PayItemType::factory()->create();

        $this->withToken($this->hrToken)->deleteJson(self::PAY_ITEM_TYPES_URL.'/'.$usedType->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => PayItemTypeController::USED_DELETE_MESSAGE]);
        $this->withToken($this->hrToken)->deleteJson(self::PAY_ITEM_TYPES_URL.'/'.$unusedType->id)->assertNoContent();

        $this->assertDatabaseHas('pay_item_types', ['id' => $usedType->id]);
        $this->assertDatabaseMissing('pay_item_types', ['id' => $unusedType->id]);
        $this->withToken($this->hrToken)->deleteJson(self::PAY_ITEM_TYPES_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_an_account_a_type_points_to_is_used_and_cannot_be_deleted(): void
    {
        $adminToken = $this->createHrAdminToken();
        $referencedAccount = Account::factory()->create(['type' => 'expense', 'subtype' => 'operating_expense']);
        PayItemType::factory()->create(['account_id' => $referencedAccount->id]);

        $this->withToken($adminToken)->getJson('/api/mis/accounts/'.$referencedAccount->id)->assertOk()->assertJsonPath('account.is_used', true);
        $this->withToken($adminToken)->deleteJson('/api/mis/accounts/'.$referencedAccount->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => AccountController::USED_DELETE_MESSAGE]);
    }

    public function test_a_type_used_by_a_payroll_run_item_or_adjustment_cannot_be_deleted(): void
    {
        $itemType = PayItemType::factory()->create();
        PayrollRunItem::factory()->create(['pay_item_type_id' => $itemType->id]);
        $adjustmentType = PayItemType::factory()->create();
        PayrollRunAdjustment::factory()->create(['pay_item_type_id' => $adjustmentType->id]);

        foreach ([$itemType, $adjustmentType] as $usedType) {
            $this->withToken($this->hrToken)->getJson(self::PAY_ITEM_TYPES_URL.'/'.$usedType->id)->assertOk()->assertJsonPath('pay_item_type.is_used', true);
            $this->withToken($this->hrToken)->deleteJson(self::PAY_ITEM_TYPES_URL.'/'.$usedType->id)
                ->assertUnprocessable()
                ->assertExactJson(['message' => PayItemTypeController::USED_DELETE_MESSAGE]);
        }
    }
}
