<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\EmployeeLoan;
use App\Models\PayItemType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class PayItemTypeMigrationTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    // code => [name, kind, taxable, 13th / SSS / PhilHealth / Pag-IBIG flags, account code, system]
    private const EXPECTED_TYPES = [
        'BASIC' => ['Basic pay', 'earning', 'yes', [true, true, true, true], '5010', true],
        'OVERTIME' => ['Overtime', 'earning', 'yes', [false, false, false, false], '5010', false],
        'HOLIDAY_PAY' => ['Holiday pay', 'earning', 'yes', [false, false, false, false], '5010', false],
        'NIGHT_DIFF' => ['Night differential', 'earning', 'yes', [false, false, false, false], '5010', false],
        'RICE' => ['Rice allowance', 'earning', 'de_minimis', [false, false, false, false], '5020', false],
        'CLOTHING' => ['Clothing allowance', 'earning', 'de_minimis', [false, false, false, false], '5020', false],
        'TRANSPORTATION' => ['Transportation allowance', 'earning', 'yes', [false, false, false, false], '5020', false],
        'HONORARIUM' => ['Honorarium', 'earning', 'yes', [false, false, false, false], '5010', false],
        'ADJUSTMENT' => ['Adjustment', 'earning', 'yes', [false, false, false, false], '5010', false],
        'ABSENCES' => ['Absences', 'deduction', 'yes', [true, true, true, true], '5010', true],
        'TARDINESS' => ['Tardiness / undertime', 'deduction', 'yes', [true, true, true, true], '5010', true],
        'SSS_LOAN' => ['SSS loan', 'deduction', 'no', [false, false, false, false], '2120', true],
        'PAGIBIG_LOAN' => ['Pag-IBIG loan', 'deduction', 'no', [false, false, false, false], '2120', true],
        'CASH_ADVANCE' => ['Cash advance', 'deduction', 'no', [false, false, false, false], '1120', false],
        'OTHER_DEDUCTION' => ['Other deduction', 'deduction', 'no', [false, false, false, false], '1120', false],
    ];

    private Migration $typeSeed;

    private Migration $accountSeed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->typeSeed = require glob(database_path('migrations/*_seed_pay_item_types.php'))[0];
        $this->accountSeed = require glob(database_path('migrations/*_seed_payroll_accounts.php'))[0];
    }

    public function test_the_seeded_catalog_equals_the_planned_table(): void
    {
        $storedTypes = PayItemType::with('account')->whereNotIn('code', [...PayItemType::YEAR_END_CODES, PayItemType::CODE_BENEFIT_PREMIUM])->get()->keyBy('code');

        $this->assertCount(count(self::EXPECTED_TYPES), $storedTypes);

        foreach (self::EXPECTED_TYPES as $code => [$name, $kind, $taxable, $flags, $accountCode, $isSystem]) {
            $storedType = $storedTypes[$code];
            $this->assertSame([$name, $kind, $taxable, $accountCode, $isSystem], [$storedType->name, $storedType->kind, $storedType->taxable, $storedType->account->code, $storedType->is_system], $code);
            $this->assertSame($flags, array_map(fn (string $flagAttribute) => $storedType->{$flagAttribute}, PayItemType::FLAG_ATTRIBUTES), $code);
        }
    }

    public function test_exactly_the_five_system_codes_are_system_and_the_accounts_are_seeded(): void
    {
        $systemCodes = PayItemType::whereNotIn('code', [...PayItemType::YEAR_END_CODES, PayItemType::CODE_BENEFIT_PREMIUM])->where('is_system', true)->orderBy('code')->pluck('code')->all();

        $this->assertSame(['ABSENCES', 'BASIC', 'PAGIBIG_LOAN', 'SSS_LOAN', 'TARDINESS'], $systemCodes);
        $this->assertSame(['asset', 'current_asset'], [Account::where('code', '1120')->value('type'), Account::where('code', '1120')->value('subtype')]);
        $this->assertSame(['liability', 'current_liability'], [Account::where('code', '2120')->value('type'), Account::where('code', '2120')->value('subtype')]);

        $this->accountSeed->up();
        $this->typeSeed->up();

        $this->assertSame(1, Account::where('code', '1120')->count());
        $this->assertSame(1, Account::where('code', '2120')->count());
        $this->assertSame(count(self::EXPECTED_TYPES), PayItemType::whereNotIn('code', [...PayItemType::YEAR_END_CODES, PayItemType::CODE_BENEFIT_PREMIUM])->count());
    }

    public function test_down_of_the_types_seed_keeps_an_edited_row_and_a_row_used_by_a_loan(): void
    {
        PayItemType::findByCode('OVERTIME')->update(['name' => 'Overtime pay']);
        EmployeeLoan::factory()->create(['pay_item_type_id' => PayItemType::findByCode('CASH_ADVANCE')->id]);

        $this->typeSeed->down();

        $this->assertSame(['CASH_ADVANCE', 'OVERTIME'], PayItemType::whereNotIn('code', [...PayItemType::YEAR_END_CODES, PayItemType::CODE_BENEFIT_PREMIUM])->orderBy('code')->pluck('code')->all());
    }

    public function test_down_of_the_accounts_seed_keeps_an_account_a_type_references(): void
    {
        $this->accountSeed->down();

        $this->assertSame(1, Account::where('code', '1120')->count());
        $this->assertSame(1, Account::where('code', '2120')->count());

        PayItemType::query()->delete();
        $this->accountSeed->down();

        $this->assertSame(0, Account::whereIn('code', ['1120', '2120'])->count());
    }
}
