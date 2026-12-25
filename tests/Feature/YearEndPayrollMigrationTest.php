<?php

namespace Tests\Feature;

use App\Models\LeaveType;
use App\Models\PayItemType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class YearEndPayrollMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_four_system_types_are_seeded_on_the_planned_accounts(): void
    {
        $storedTypes = PayItemType::with('account')->whereIn('code', PayItemType::YEAR_END_CODES)->get()->keyBy('code');

        $this->assertCount(4, $storedTypes);

        foreach ([
            'THIRTEENTH_MONTH' => ['Thirteenth month pay', 'no', '5020'],
            'THIRTEENTH_TAXABLE' => ['Thirteenth month pay (taxable)', 'yes', '5020'],
            'LEAVE_CONVERSION' => ['Leave conversion', 'yes', '5010'],
            'TAX_REFUND' => ['Tax refund', 'no', '2100'],
        ] as $code => [$name, $taxable, $accountCode]) {
            $storedType = $storedTypes[$code];
            $this->assertSame(['earning', $name, $taxable, $accountCode, true], [$storedType->kind, $storedType->name, $storedType->taxable, $storedType->account->code, $storedType->is_system], $code);
            $this->assertSame([false, false, false, false], array_map(fn (string $flag) => $storedType->{$flag}, PayItemType::FLAG_ATTRIBUTES), $code);
        }
    }

    public function test_only_the_service_incentive_leave_is_cash_convertible(): void
    {
        $this->assertSame(['SIL'], LeaveType::where('is_cash_convertible', true)->pluck('code')->all());
        $this->assertTrue(LeaveType::count() > 1);
    }

    public function test_the_seven_migrations_roll_back_and_run_again(): void
    {
        // the eight mis-62 migrations, the eleven mis-61 migrations, the ten mis-60 migrations, the four mis-59 migrations and the mis-58 employer profiles migration are newer, so they roll back first
        Artisan::call('migrate:rollback', ['--step' => 41]);

        $this->assertFalse(Schema::hasTable('tax_annualizations'));
        $this->assertFalse(Schema::hasTable('previous_employer_incomes'));
        $this->assertFalse(Schema::hasTable('tax_exemption_ceilings'));
        $this->assertFalse(Schema::hasColumn('payroll_runs', 'purpose'));
        $this->assertFalse(Schema::hasColumn('leave_types', 'is_cash_convertible'));
        $this->assertSame(0, PayItemType::whereIn('code', PayItemType::YEAR_END_CODES)->count());

        Artisan::call('migrate');

        $this->assertTrue(Schema::hasTable('tax_annualizations'));
        $this->assertTrue(Schema::hasColumns('payroll_runs', ['purpose', 'thirteenth_month_percent']));
        $this->assertSame(4, PayItemType::whereIn('code', PayItemType::YEAR_END_CODES)->count());
        $this->assertSame(['SIL'], LeaveType::where('is_cash_convertible', true)->pluck('code')->all());
    }
}
