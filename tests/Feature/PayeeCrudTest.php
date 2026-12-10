<?php

namespace Tests\Feature;

use App\Http\Requests\StorePayeeRequest;
use App\Models\Account;
use App\Models\Payee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class PayeeCrudTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnfitDefaultAccounts(): array
    {
        return [
            'revenue account' => ['revenue account'],
            'asset account' => ['asset account'],
            'inactive expense account' => ['inactive expense account'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideBadInput(): array
    {
        return [
            'missing name' => ['missing name'],
            'long name' => ['long name'],
            'long tin' => ['long tin'],
            'bad email' => ['bad email'],
            'bad default account id' => ['bad default account id'],
        ];
    }

    private function resolveUnfitAccountId(string $case): int
    {
        return match ($case) {
            'revenue account' => $this->findAccountByCode('4010')->id,
            'asset account' => $this->findAccountByCode('1020')->id,
            default => Account::factory()->inactive()->create(['type' => Account::TYPE_EXPENSE, 'subtype' => Account::SUBTYPE_OPERATING_EXPENSE])->id,
        };
    }

    public function test_list_returns_payees_in_name_order_with_the_exact_keys(): void
    {
        $this->createPayee(['name' => 'Zeta Supplies', 'default_expense_account_id' => $this->findAccountByCode('5030')->id]);
        $this->createPayee(['name' => 'Alpha Supplies']);

        $response = $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL)->assertOk();

        $this->assertSame(['Alpha Supplies', 'Zeta Supplies'], array_column($response->json('payees'), 'name'));
        $this->assertSame(self::PAYEE_KEYS, array_keys($response->json('payees.1')));
        $this->assertSame(['id', 'code', 'name', 'is_active'], array_keys($response->json('payees.1.default_expense_account')));
        $this->assertNull($response->json('payees.0.default_expense_account'));
        $this->assertSame(['current_page', 'last_page', 'per_page', 'total'], array_keys($response->json('meta')));
    }

    public function test_list_searches_by_name_and_tin_and_filters_by_status(): void
    {
        $this->createPayee(['name' => 'Alpha Supplies', 'tin' => '123-456-789']);
        $beta = $this->createPayee(['name' => 'Beta Trading']);
        $this->sendAs($this->accountantToken, 'PUT', self::PAYEES_URL.'/'.$beta['id'].'/deactivate')->assertOk();

        $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL.'?search=alpha')->assertOk()->assertJsonCount(1, 'payees');
        $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL.'?search=123-456')->assertOk()->assertJsonPath('payees.0.name', 'Alpha Supplies');
        $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL.'?status=inactive')->assertOk()->assertJsonPath('payees.0.name', 'Beta Trading')->assertJsonCount(1, 'payees');
        $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL.'?status=active')->assertOk()->assertJsonPath('payees.0.name', 'Alpha Supplies')->assertJsonCount(1, 'payees');
        $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL.'?status=gone')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_show_returns_one_payee(): void
    {
        $payee = $this->createPayee();

        $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL.'/'.$payee['id'])
            ->assertOk()
            ->assertJsonPath('payee.name', self::PAYEE_NAME)
            ->assertJson(fn ($json) => $json->has('payee', fn ($payeeJson) => $payeeJson->hasAll(self::PAYEE_KEYS)));
    }

    public function test_show_returns_404_for_an_unknown_payee(): void
    {
        $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL.'/999999')->assertNotFound();
    }

    public function test_create_stores_the_tin_and_the_default_expense_account(): void
    {
        $expenseAccount = $this->findAccountByCode('5030');

        $response = $this->createPayee([
            'tin' => '123-456-789-000',
            'address' => '1 Main St',
            'contact_no' => '09171234567',
            'email' => 'billing@meralco.test',
            'default_expense_account_id' => $expenseAccount->id,
        ]);

        $this->assertSame(self::PAYEE_KEYS, array_keys($response));
        $this->assertSame(['id' => $expenseAccount->id, 'code' => '5030', 'name' => 'Utilities', 'is_active' => true], $response['default_expense_account']);
        $this->assertTrue($response['is_active']);
        $this->assertFalse($response['is_used']);
        $this->assertSame('123-456-789-000', $response['tin']);
    }

    public function test_create_with_only_a_name_leaves_the_rest_null(): void
    {
        $response = $this->createPayee();

        $this->assertNull($response['tin']);
        $this->assertNull($response['address']);
        $this->assertNull($response['contact_no']);
        $this->assertNull($response['email']);
        $this->assertNull($response['default_expense_account']);
    }

    public function test_name_taken_ignoring_case(): void
    {
        $this->createPayee();

        $this->sendAs($this->accountantToken, 'POST', self::PAYEES_URL, ['name' => 'MERALCO INC.'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => StorePayeeRequest::NAME_TAKEN_MESSAGE]);
        $this->assertSame(1, Payee::count());
    }

    public function test_an_inactive_payee_still_holds_its_name(): void
    {
        $payee = $this->createPayee();
        $this->sendAs($this->accountantToken, 'PUT', self::PAYEES_URL.'/'.$payee['id'].'/deactivate')->assertOk();

        $this->sendAs($this->accountantToken, 'POST', self::PAYEES_URL, ['name' => 'meralco inc.'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => StorePayeeRequest::NAME_TAKEN_MESSAGE]);
    }

    public function test_update_keeps_its_own_name_with_a_case_change(): void
    {
        $payee = $this->createPayee(['tin' => '111']);

        $response = $this->sendAs($this->accountantToken, 'PUT', self::PAYEES_URL.'/'.$payee['id'], ['name' => 'MERALCO INC.'])->assertOk();

        $this->assertSame('MERALCO INC.', $response->json('payee.name'));
        $this->assertNull($response->json('payee.tin'));
    }

    public function test_update_to_another_payees_name_is_refused(): void
    {
        $this->createPayee();
        $other = $this->createPayee(['name' => 'Office Depot']);

        $this->sendAs($this->accountantToken, 'PUT', self::PAYEES_URL.'/'.$other['id'], ['name' => 'meralco inc.'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => StorePayeeRequest::NAME_TAKEN_MESSAGE]);
        $this->assertSame('Office Depot', Payee::findOrFail($other['id'])->name);
    }

    #[DataProvider('provideUnfitDefaultAccounts')]
    public function test_default_account_must_be_active_expense(string $case): void
    {
        $this->sendAs($this->accountantToken, 'POST', self::PAYEES_URL, ['name' => self::PAYEE_NAME, 'default_expense_account_id' => $this->resolveUnfitAccountId($case)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['default_expense_account_id' => StorePayeeRequest::DEFAULT_ACCOUNT_MESSAGE]);
        $this->assertSame(0, Payee::count());
    }

    #[DataProvider('provideBadInput')]
    public function test_payee_rejects_bad_input(string $case): void
    {
        [$payload, $errorField] = match ($case) {
            'missing name' => [[], 'name'],
            'long name' => [['name' => str_repeat('a', 151)], 'name'],
            'long tin' => [['name' => self::PAYEE_NAME, 'tin' => str_repeat('1', 21)], 'tin'],
            'bad email' => [['name' => self::PAYEE_NAME, 'email' => 'nope'], 'email'],
            default => [['name' => self::PAYEE_NAME, 'default_expense_account_id' => 'abc'], 'default_expense_account_id'],
        };

        $this->sendAs($this->accountantToken, 'POST', self::PAYEES_URL, $payload)->assertUnprocessable()->assertJsonValidationErrors($errorField);
        $this->assertSame(0, Payee::count());
    }
}
