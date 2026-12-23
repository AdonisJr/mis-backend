<?php

namespace Tests\Feature\Concerns;

use App\Models\DisbursementVoucher;
use App\Models\JournalEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

trait InteractsWithDisbursements
{
    use InteractsWithBillingPosting;

    private const PAYEES_URL = '/api/mis/payees';

    private const VOUCHERS_URL = '/api/mis/disbursement-vouchers';

    private const CHECK_REGISTER_URL = '/api/mis/reports/check-register';

    private const PAYEE_KEYS = ['id', 'name', 'tin', 'address', 'contact_no', 'email', 'default_expense_account', 'is_active', 'is_used', 'created_at', 'updated_at'];

    private const VOUCHER_ROW_KEYS = [
        'id', 'voucher_number', 'status', 'voucher_date', 'payee', 'particulars', 'payment_method', 'source_account', 'gross_amount', 'withholding_tax_amount', 'net_amount',
        'release_date', 'created_at',
    ];

    private const VOUCHER_KEYS = [
        'id', 'voucher_number', 'status', 'voucher_date', 'payee', 'particulars', 'reference_no', 'payment_method', 'source_account', 'lines', 'gross_amount', 'withholding_tax_amount',
        'atc_code', 'net_amount', 'check_number', 'check_date', 'bank_reference', 'release_date', 'prepared_by', 'created_at', 'approved_by', 'approved_at', 'released_by', 'released_at',
        'cancelled_by', 'cancelled_at', 'voided_by', 'voided_at', 'void_reason', 'can_edit', 'can_approve', 'can_release', 'can_cancel', 'can_void',
    ];

    private const VOUCHER_LINE_KEYS = ['id', 'account', 'description', 'amount', 'remittance_agency', 'remittance_month'];

    private const REGISTER_ROW_KEYS = [
        'id', 'release_date', 'voucher_number', 'payee', 'payment_method', 'check_number', 'check_date', 'bank_reference', 'particulars', 'source_account', 'gross_amount',
        'withholding_tax_amount', 'net_amount', 'status', 'voided_at',
    ];

    private const TODAY = '2030-07-15';

    private const VOUCHER_DATE = '2030-07-10';

    private const RELEASE_DATE = '2030-07-12';

    private const LINE_AMOUNT = '10000.00';

    private const SECOND_LINE_AMOUNT = '2500.00';

    private const WITHHOLDING = '200.00';

    private const PAYEE_NAME = 'Meralco Inc.';

    private string $accountantToken;

    private string $secondAdminToken;

    private function setUpDisbursementFixtures(): void
    {
        $this->setUpFeeFixtures();
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 10:00:00', self::MANILA));
        $this->accountantToken = $this->createAccountantToken();
        $this->secondAdminToken = $this->createTokenFor(User::factory()->admin()->create(['email' => 'second@admin.test']));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function createPayee(array $overrides = []): array
    {
        return $this->sendAs($this->accountantToken, 'POST', self::PAYEES_URL, ['name' => self::PAYEE_NAME, ...$overrides])->assertCreated()->json('payee');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildVoucherPayload(int $payeeId, array $overrides = []): array
    {
        return [
            'payee_id' => $payeeId,
            'voucher_date' => self::VOUCHER_DATE,
            'particulars' => 'July electricity',
            'payment_method' => DisbursementVoucher::METHOD_CHECK,
            'withholding_tax_amount' => self::WITHHOLDING,
            'lines' => [
                ['account_id' => $this->findAccountByCode('5030')->id, 'amount' => self::LINE_AMOUNT],
                ['account_id' => $this->findAccountByCode('5050')->id, 'amount' => self::SECOND_LINE_AMOUNT],
            ],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createDraft(string $token, array $payload): TestResponse
    {
        return $this->sendAs($token, 'POST', self::VOUCHERS_URL, $payload);
    }

    private function approveAs(string $token, int $voucherId): TestResponse
    {
        return $this->sendAs($token, 'PUT', self::VOUCHERS_URL.'/'.$voucherId.'/approve');
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function releaseVoucher(int $voucherId, array $fields): TestResponse
    {
        return $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$voucherId.'/release', $fields);
    }

    private function cancelVoucher(int $voucherId): TestResponse
    {
        return $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$voucherId.'/cancel');
    }

    private function voidVoucher(int $voucherId, string $reason = 'Check lost'): TestResponse
    {
        return $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$voucherId.'/void', ['void_reason' => $reason]);
    }

    /**
     * An accountant prepares, another admin approves.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function createApprovedVoucher(array $overrides = []): array
    {
        $payeeId = $this->createPayee(['name' => 'Payee '.uniqid()])['id'];
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payeeId, $overrides))->assertCreated()->json('disbursement_voucher');

        return $this->approveAs($this->secondAdminToken, $draft['id'])->assertOk()->json('disbursement_voucher');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function createReleasedVoucher(array $overrides = []): array
    {
        $approved = $this->createApprovedVoucher($overrides);

        return $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-1001', 'check_date' => self::RELEASE_DATE])
            ->assertOk()->json('disbursement_voucher');
    }

    private function findVoucherEntry(int $voucherId): ?JournalEntry
    {
        return JournalEntry::originalsFor(JournalEntry::buildForSource(DisbursementVoucher::findOrFail($voucherId)))->first();
    }
}
