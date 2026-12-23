<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\PayrollPayment;
use App\Models\PostingMapping;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollPostingSeedMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED_MAPPINGS = ['salaries_payable' => '2130', 'contributions_payable' => '2110', 'employer_contributions_expense' => '5020'];

    private Migration $accountSeed;

    private Migration $mappingSeed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountSeed = require glob(database_path('migrations/*_seed_salaries_payable_account.php'))[0];
        $this->mappingSeed = require glob(database_path('migrations/*_seed_payroll_posting_mappings.php'))[0];
    }

    public function test_the_salaries_payable_account_is_inserted(): void
    {
        $account = Account::where('code', '2130')->firstOrFail();

        $this->assertSame(['Salaries Payable', 'liability', 'current_liability', false, true], [$account->name, $account->type, $account->subtype, $account->is_contra, $account->is_active]);
    }

    public function test_a_rerun_inserts_nothing(): void
    {
        $accountCount = Account::count();
        $mappingCount = PostingMapping::count();

        $this->accountSeed->up();
        $this->mappingSeed->up();

        $this->assertSame($accountCount, Account::count());
        $this->assertSame($mappingCount, PostingMapping::count());
    }

    public function test_the_three_purposes_map_to_the_payable_expense_and_contribution_accounts(): void
    {
        foreach (self::EXPECTED_MAPPINGS as $purpose => $code) {
            $this->assertSame($code, PostingMapping::where('purpose', $purpose)->firstOrFail()->account->code, $purpose);
        }
    }

    public function test_a_rerun_keeps_an_edited_mapping(): void
    {
        $editedAccount = Account::where('code', '2100')->firstOrFail();
        PostingMapping::where('purpose', 'salaries_payable')->update(['account_id' => $editedAccount->id]);

        $this->mappingSeed->up();

        $this->assertSame($editedAccount->id, PostingMapping::where('purpose', 'salaries_payable')->value('account_id'));
    }

    public function test_rollback_keeps_a_used_salaries_payable_account(): void
    {
        $salariesPayable = Account::where('code', '2130')->firstOrFail();
        PayrollPayment::factory()->create(['bank_account_id' => $salariesPayable->id]);

        $this->mappingSeed->down();
        $this->accountSeed->down();

        $this->assertSame(1, Account::where('code', '2130')->count());
        $this->assertSame(0, PostingMapping::whereIn('purpose', array_keys(self::EXPECTED_MAPPINGS))->count());
    }
}
