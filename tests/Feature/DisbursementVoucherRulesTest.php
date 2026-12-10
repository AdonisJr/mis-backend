<?php

namespace Tests\Feature;

use App\Http\Requests\StoreDisbursementVoucherRequest;
use App\Models\Account;
use App\Models\DisbursementVoucher;
use App\Support\JournalPosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class DisbursementVoucherRulesTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    private const GROSS = '12500.00';

    private int $payeeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
        $this->payeeId = $this->createPayee()['id'];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideRejectedLineAccounts(): array
    {
        return [
            'revenue 4010' => ['4010'],
            'contra asset 1590' => ['1590'],
            'inactive expense' => ['inactive'],
            'equity 3010' => ['3010'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideAcceptedLineAccounts(): array
    {
        return [
            'expense 5030' => ['5030'],
            'asset 1200' => ['1200'],
            'liability 2010' => ['2010'],
        ];
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function provideRejectedLineAmounts(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-1'],
            'three decimals' => ['1.005'],
            'missing' => [null],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideRejectedWithholdings(): array
    {
        return [
            'negative' => ['-0.01'],
            'equal to gross' => ['12500.00'],
            'above gross' => ['12500.01'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSourceDefaults(): array
    {
        return [
            'check' => ['check', '1020'],
            'bank transfer' => ['bank_transfer', '1020'],
            'cash' => ['cash', '1010'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideRejectedSources(): array
    {
        return [
            'expense account' => ['5030'],
            'inactive asset' => ['inactive'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideBadHeaders(): array
    {
        return [
            'missing payee' => ['missing payee'],
            'tomorrow date' => ['tomorrow date'],
            'long particulars' => ['long particulars'],
            'bad method' => ['bad method'],
            'long atc code' => ['long atc code'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildPayload(array $overrides = []): array
    {
        return $this->buildVoucherPayload($this->payeeId, $overrides);
    }

    private function resolveAccountId(string $codeOrInactive): int
    {
        if ($codeOrInactive === 'inactive') {
            return Account::factory()->inactive()->create(['type' => Account::TYPE_EXPENSE, 'subtype' => Account::SUBTYPE_OPERATING_EXPENSE])->id;
        }

        return $this->findAccountByCode($codeOrInactive)->id;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function buildPayloadWithLines(array $lines, string $withholding = self::WITHHOLDING): array
    {
        return $this->buildPayload(['lines' => $lines, 'withholding_tax_amount' => $withholding]);
    }

    public function test_a_voucher_needs_at_least_one_line(): void
    {
        $this->createDraft($this->accountantToken, $this->buildPayload(['lines' => []]))->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->assertSame(0, DisbursementVoucher::count());
    }

    #[DataProvider('provideRejectedLineAccounts')]
    public function test_line_account_rejected(string $codeOrInactive): void
    {
        $payload = $this->buildPayloadWithLines([['account_id' => $this->resolveAccountId($codeOrInactive), 'amount' => self::GROSS]]);

        $this->createDraft($this->accountantToken, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.account_id' => StoreDisbursementVoucherRequest::LINE_ACCOUNT_MESSAGE]);
        $this->assertSame(0, DisbursementVoucher::count());
    }

    #[DataProvider('provideAcceptedLineAccounts')]
    public function test_line_account_accepted(string $code): void
    {
        $payload = $this->buildPayloadWithLines([['account_id' => $this->findAccountByCode($code)->id, 'amount' => self::GROSS]]);

        $this->createDraft($this->accountantToken, $payload)->assertCreated()->assertJsonPath('disbursement_voucher.lines.0.account.code', $code);
    }

    #[DataProvider('provideRejectedLineAmounts')]
    public function test_line_amount_rejected(?string $amount): void
    {
        $line = ['account_id' => $this->findAccountByCode('5030')->id];

        if ($amount !== null) {
            $line['amount'] = $amount;
        }

        $this->createDraft($this->accountantToken, $this->buildPayloadWithLines([$line]))->assertUnprocessable()->assertJsonValidationErrors('lines.0.amount');
        $this->assertSame(0, DisbursementVoucher::count());
    }

    #[DataProvider('provideRejectedWithholdings')]
    public function test_withholding_rejected(string $withholding): void
    {
        $this->createDraft($this->accountantToken, $this->buildPayload(['withholding_tax_amount' => $withholding]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('withholding_tax_amount');
        $this->assertSame(0, DisbursementVoucher::count());
    }

    public function test_a_blank_withholding_is_saved_as_zero_and_a_literal_zero_is_accepted(): void
    {
        $blankResponse = $this->createDraft($this->accountantToken, $this->buildPayload(['withholding_tax_amount' => null]))->assertCreated();
        $zeroResponse = $this->createDraft($this->accountantToken, $this->buildPayload(['withholding_tax_amount' => '0']))->assertCreated();

        $this->assertSame('0.00', $blankResponse->json('disbursement_voucher.withholding_tax_amount'));
        $this->assertSame('12500.00', $blankResponse->json('disbursement_voucher.net_amount'));
        $this->assertSame('0.00', $zeroResponse->json('disbursement_voucher.withholding_tax_amount'));
    }

    public function test_a_withholding_just_below_the_gross_is_accepted(): void
    {
        $response = $this->createDraft($this->accountantToken, $this->buildPayload(['withholding_tax_amount' => '12499.99']))->assertCreated();

        $this->assertSame('0.01', $response->json('disbursement_voucher.net_amount'));
    }

    public function test_a_gross_above_the_journal_limit_is_refused(): void
    {
        $accountId = $this->findAccountByCode('5030')->id;
        $payload = $this->buildPayloadWithLines([
            ['account_id' => $accountId, 'amount' => '999999999.99'],
            ['account_id' => $accountId, 'amount' => '0.01'],
        ]);

        $this->createDraft($this->accountantToken, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines' => StoreDisbursementVoucherRequest::GROSS_OVER_LIMIT_MESSAGE]);
    }

    public function test_fifty_one_lines_are_refused(): void
    {
        $line = ['account_id' => $this->findAccountByCode('5030')->id, 'amount' => '1.00'];

        $this->createDraft($this->accountantToken, $this->buildPayloadWithLines(array_fill(0, 51, $line)))->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->createDraft($this->accountantToken, $this->buildPayloadWithLines(array_fill(0, 50, $line), '0'))->assertCreated();
    }

    #[DataProvider('provideSourceDefaults')]
    public function test_source_account_defaults_by_method(string $method, string $expectedCode): void
    {
        $this->createDraft($this->accountantToken, $this->buildPayload(['payment_method' => $method]))
            ->assertCreated()
            ->assertJsonPath('disbursement_voucher.source_account.code', $expectedCode);
    }

    #[DataProvider('provideRejectedSources')]
    public function test_source_account_rejected(string $codeOrInactive): void
    {
        $accountId = $codeOrInactive === 'inactive'
            ? Account::factory()->inactive()->create()->id
            : $this->resolveAccountId($codeOrInactive);
        $expectedMessage = $codeOrInactive === 'inactive' ? JournalPosting::ACCOUNT_INACTIVE_MESSAGE : StoreDisbursementVoucherRequest::SOURCE_ACCOUNT_TYPE_MESSAGE;

        $this->createDraft($this->accountantToken, $this->buildPayload(['source_account_id' => $accountId]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_account_id' => $expectedMessage]);
    }

    public function test_an_unmapped_default_with_a_blank_source_is_refused(): void
    {
        $this->unmapPurpose('cash_in_bank');

        $this->createDraft($this->accountantToken, $this->buildPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_account_id' => StoreDisbursementVoucherRequest::SOURCE_ACCOUNT_REQUIRED_MESSAGE]);
    }

    #[DataProvider('provideBadHeaders')]
    public function test_voucher_rejects_bad_header(string $case): void
    {
        [$overrides, $errorField] = match ($case) {
            'missing payee' => [['payee_id' => null], 'payee_id'],
            'tomorrow date' => [['voucher_date' => '2030-07-16'], 'voucher_date'],
            'long particulars' => [['particulars' => str_repeat('a', 501)], 'particulars'],
            'bad method' => [['payment_method' => 'gcash'], 'payment_method'],
            default => [['atc_code' => str_repeat('W', 11)], 'atc_code'],
        };

        $this->createDraft($this->accountantToken, $this->buildPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors($errorField);
        $this->assertSame(0, DisbursementVoucher::count());
    }
}
