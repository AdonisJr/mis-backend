<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\PayItemType;
use App\Models\PayrollRunItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BenefitSeedMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_account_and_the_system_type_are_seeded(): void
    {
        $account = Account::where('code', '2140')->firstOrFail();
        $type = PayItemType::findByCode(PayItemType::CODE_BENEFIT_PREMIUM);

        $this->assertSame(['Benefit Premiums Payable', 'liability', 'current_liability', false], [$account->name, $account->type, $account->subtype, $account->is_contra]);
        $this->assertSame(['deduction', 'Benefit premium', 'no', $account->id, true], [$type->kind, $type->name, $type->taxable, $type->account_id, $type->is_system]);
        $this->assertSame([false, false, false, false], array_map(fn (string $flag) => $type->{$flag}, PayItemType::FLAG_ATTRIBUTES));
    }

    public function test_the_type_seed_down_keeps_a_used_type_and_removes_an_unused_one(): void
    {
        $seed = require glob(database_path('migrations/*_seed_benefit_premium_pay_item_type.php'))[0];
        $item = PayrollRunItem::factory()->create(['pay_item_type_id' => PayItemType::findByCode('BENEFIT_PREMIUM')->id]);

        $seed->down();
        $this->assertNotNull(PayItemType::findByCode('BENEFIT_PREMIUM'));

        $item->delete();
        $seed->down();
        $this->assertNull(PayItemType::findByCode('BENEFIT_PREMIUM'));

        $seed->up();
        $this->assertNotNull(PayItemType::findByCode('BENEFIT_PREMIUM'));
    }
}
