<?php

namespace Tests\Feature;

use App\Models\Account;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class AccountOptionTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_hr_gets_the_active_accounts_by_code_without_inactive_ones(): void
    {
        $inactiveAccount = Account::factory()->inactive()->create();

        $optionsResponse = $this->withToken($this->hrToken)->getJson(self::ACCOUNT_OPTIONS_URL)->assertOk();

        $this->assertSame(['id', 'code', 'name', 'type'], array_keys($optionsResponse->json('account_options.0')));
        $optionCodes = array_column($optionsResponse->json('account_options'), 'code');
        $this->assertSame(Account::where('is_active', true)->count(), count($optionCodes));
        $this->assertNotContains($inactiveAccount->code, $optionCodes);
        $this->assertSame('1010', $optionCodes[0]);
        $sortedCodes = $optionCodes;
        sort($sortedCodes);
        $this->assertSame($sortedCodes, $optionCodes);
    }

    public function test_the_kind_limits_the_account_types(): void
    {
        $earningTypes = array_unique(array_column($this->withToken($this->hrToken)->getJson(self::ACCOUNT_OPTIONS_URL.'?kind=earning')->assertOk()->json('account_options'), 'type'));
        $deductionTypes = array_unique(array_column($this->withToken($this->hrToken)->getJson(self::ACCOUNT_OPTIONS_URL.'?kind=deduction')->assertOk()->json('account_options'), 'type'));

        $this->assertSame(['expense'], array_values($earningTypes));
        $this->assertEqualsCanonicalizing(['asset', 'liability'], array_values($deductionTypes));
    }

    public function test_an_invalid_kind_is_rejected(): void
    {
        $this->withToken($this->hrToken)->getJson(self::ACCOUNT_OPTIONS_URL.'?kind=bogus')->assertUnprocessable()->assertJsonValidationErrors('kind');
    }
}
