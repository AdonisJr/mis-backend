<?php

namespace Tests\Feature;

use App\Http\Controllers\DisbursementVoucherController;
use App\Models\Account;
use App\Models\DisbursementVoucher;
use App\Support\JournalPosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class DisbursementVoucherLifecycleTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function provideReleaseDateEdges(): array
    {
        return [
            'on the voucher date' => ['2030-07-10', 200],
            'before the voucher date' => ['2030-07-09', 422],
            'tomorrow' => ['2030-07-16', 422],
        ];
    }

    /**
     * @return array<string, array{string, array<string, string>, string}>
     */
    public static function provideMissingMethodDetails(): array
    {
        return [
            'check without number' => ['check', ['check_date' => '2030-07-12'], 'check_number'],
            'check without date' => ['check', ['check_number' => 'CHK-1'], 'check_date'],
            'bank transfer without reference' => ['bank_transfer', [], 'bank_reference'],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function provideBadVoidReasons(): array
    {
        return [
            'missing' => [[]],
            'too long' => [['void_reason' => str_repeat('a', 501)]],
        ];
    }

    /**
     * @param  array<string, mixed>  $voucher
     * @return array<string, bool>
     */
    private function pickFlags(array $voucher): array
    {
        return array_intersect_key($voucher, array_flip(['can_edit', 'can_approve', 'can_release', 'can_cancel', 'can_void']));
    }

    /** @return array<string, mixed> */
    private function fetchVoucherAs(string $token, int $voucherId): array
    {
        return $this->sendAs($token, 'GET', self::VOUCHERS_URL.'/'.$voucherId)->assertOk()->json('disbursement_voucher');
    }

    public function test_create_returns_a_draft_with_the_exact_keys_and_totals(): void
    {
        $payee = $this->createPayee();

        $voucher = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated()->json('disbursement_voucher');

        $this->assertSame(self::VOUCHER_KEYS, array_keys($voucher));
        $this->assertSame(self::VOUCHER_LINE_KEYS, array_keys($voucher['lines'][0]));
        $this->assertSame(['id', 'code', 'name', 'is_active'], array_keys($voucher['lines'][0]['account']));
        $this->assertSame(['id', 'name', 'tin', 'is_active'], array_keys($voucher['payee']));
        $this->assertSame(['id', 'code', 'name', 'is_active'], array_keys($voucher['source_account']));
        $this->assertSame('draft', $voucher['status']);
        $this->assertNull($voucher['voucher_number']);
        $this->assertSame('12500.00', $voucher['gross_amount']);
        $this->assertSame('200.00', $voucher['withholding_tax_amount']);
        $this->assertSame('12300.00', $voucher['net_amount']);
        $this->assertSame('1020', $voucher['source_account']['code']);
        $this->assertSame(['id', 'name'], array_keys($voucher['prepared_by']));
        $this->assertNull($voucher['approved_by']);
    }

    public function test_update_replaces_the_lines(): void
    {
        $payee = $this->createPayee();
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated()->json('disbursement_voucher');
        $newLines = [['account_id' => $this->findAccountByCode('5060')->id, 'description' => 'Repairs', 'amount' => '700.00']];

        $updated = $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$draft['id'], $this->buildVoucherPayload($payee['id'], ['lines' => $newLines, 'withholding_tax_amount' => null]))
            ->assertOk()
            ->json('disbursement_voucher');

        $this->assertCount(1, $updated['lines']);
        $this->assertSame('Repairs', $updated['lines'][0]['description']);
        $this->assertSame('700.00', $updated['gross_amount']);
        $this->assertSame('0.00', $updated['withholding_tax_amount']);
        $this->assertSame(1, DisbursementVoucher::findOrFail($draft['id'])->lines()->count());
    }

    public function test_update_of_an_approved_voucher_is_refused(): void
    {
        $approved = $this->createApprovedVoucher();

        $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$approved['id'], $this->buildVoucherPayload($approved['payee']['id']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => DisbursementVoucherController::NOT_DRAFT_MESSAGE]);
    }

    public function test_release_by_check_stores_the_details_and_nulls_the_bank_reference(): void
    {
        $approved = $this->createApprovedVoucher();
        $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-1001', 'check_date' => '01/08/2030'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('check_date');

        $released = $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-1001', 'check_date' => '2030-08-01', 'bank_reference' => 'IGNORED'])
            ->assertOk()
            ->json('disbursement_voucher');

        $this->assertSame('released', $released['status']);
        $this->assertSame(self::RELEASE_DATE, $released['release_date']);
        $this->assertSame('CHK-1001', $released['check_number']);
        $this->assertSame('2030-08-01', $released['check_date']);
        $this->assertNull($released['bank_reference']);
        $this->assertNotNull($released['released_by']);
        $this->assertNotNull($released['released_at']);
    }

    public function test_release_of_a_draft_is_refused(): void
    {
        $payee = $this->createPayee();
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated()->json('disbursement_voucher');

        $this->releaseVoucher($draft['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-1', 'check_date' => self::RELEASE_DATE])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => DisbursementVoucherController::NOT_APPROVED_MESSAGE]);
    }

    public function test_cancel_of_a_draft_marks_it_cancelled(): void
    {
        $payee = $this->createPayee();
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated()->json('disbursement_voucher');

        $cancelled = $this->cancelVoucher($draft['id'])->assertOk()->json('disbursement_voucher');

        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertNotNull($cancelled['cancelled_at']);
        $this->assertNotNull($cancelled['cancelled_by']);
    }

    public function test_cancel_of_an_approved_voucher_keeps_its_number(): void
    {
        $approved = $this->createApprovedVoucher();

        $cancelled = $this->cancelVoucher($approved['id'])->assertOk()->json('disbursement_voucher');

        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame($approved['voucher_number'], $cancelled['voucher_number']);
    }

    public function test_cancel_of_a_released_voucher_is_refused(): void
    {
        $released = $this->createReleasedVoucher();

        $this->cancelVoucher($released['id'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => DisbursementVoucherController::NOT_CANCELLABLE_MESSAGE]);
    }

    public function test_void_of_a_released_voucher_records_who_and_why(): void
    {
        $released = $this->createReleasedVoucher();

        $voided = $this->voidVoucher($released['id'], 'Check lost')->assertOk()->json('disbursement_voucher');

        $this->assertSame('voided', $voided['status']);
        $this->assertSame('Check lost', $voided['void_reason']);
        $this->assertNotNull($voided['voided_by']);
        $this->assertNotNull($voided['voided_at']);
    }

    public function test_void_of_an_approved_voucher_is_refused(): void
    {
        $approved = $this->createApprovedVoucher();

        $this->voidVoucher($approved['id'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => DisbursementVoucherController::NOT_RELEASED_MESSAGE]);
    }

    public function test_void_twice_is_refused(): void
    {
        $released = $this->createReleasedVoucher();
        $this->voidVoucher($released['id'])->assertOk();

        $this->voidVoucher($released['id'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => DisbursementVoucherController::NOT_RELEASED_MESSAGE]);
    }

    public function test_release_twice_is_refused(): void
    {
        $released = $this->createReleasedVoucher();

        $this->releaseVoucher($released['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-2', 'check_date' => self::RELEASE_DATE])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => DisbursementVoucherController::NOT_APPROVED_MESSAGE]);
        $this->assertSame(1, $this->countVoucherEntries($released['id']));
    }

    public function test_a_cash_release_needs_no_method_details(): void
    {
        $approved = $this->createApprovedVoucher(['payment_method' => 'cash']);

        $released = $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE])->assertOk()->json('disbursement_voucher');

        $this->assertNull($released['check_number']);
        $this->assertNull($released['check_date']);
        $this->assertNull($released['bank_reference']);
    }

    public function test_an_inactive_source_account_is_refused_at_release(): void
    {
        $approved = $this->createApprovedVoucher();
        Account::findOrFail($approved['source_account']['id'])->forceFill(['is_active' => false])->save();

        $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-1', 'check_date' => self::RELEASE_DATE])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_account_id' => JournalPosting::ACCOUNT_INACTIVE_MESSAGE]);
        $this->assertSame('approved', DisbursementVoucher::findOrFail($approved['id'])->status);
    }

    public function test_list_filters_row_keys_and_search(): void
    {
        $cashDraft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($this->createPayee(['name' => 'Cash Payee'])['id'], ['payment_method' => 'cash', 'particulars' => 'Water bill', 'voucher_date' => '2030-07-01']))
            ->assertCreated()->json('disbursement_voucher');
        $approved = $this->createApprovedVoucher(['reference_no' => 'INV-77']);

        $listUrl = self::VOUCHERS_URL;
        $response = $this->sendAs($this->accountantToken, 'GET', $listUrl)->assertOk();

        $this->assertSame([$approved['id'], $cashDraft['id']], array_column($response->json('disbursement_vouchers'), 'id'));
        $this->assertSame(self::VOUCHER_ROW_KEYS, array_keys($response->json('disbursement_vouchers.0')));
        $this->assertSame(['id', 'name'], array_keys($response->json('disbursement_vouchers.0.payee')));
        $this->assertSame(['id', 'code', 'name'], array_keys($response->json('disbursement_vouchers.0.source_account')));
        $this->assertSame(['current_page', 'last_page', 'per_page', 'total'], array_keys($response->json('meta')));
        $this->assertSame([$cashDraft['id']], array_column($this->sendAs($this->accountantToken, 'GET', $listUrl.'?status=draft')->json('disbursement_vouchers'), 'id'));
        $this->assertSame([$cashDraft['id']], array_column($this->sendAs($this->accountantToken, 'GET', $listUrl.'?payment_method=cash')->json('disbursement_vouchers'), 'id'));
        $this->assertSame([$cashDraft['id']], array_column($this->sendAs($this->accountantToken, 'GET', $listUrl.'?payee_id='.$cashDraft['payee']['id'])->json('disbursement_vouchers'), 'id'));
        $this->assertSame([$cashDraft['id']], array_column($this->sendAs($this->accountantToken, 'GET', $listUrl.'?date_from=2030-07-01&date_to=2030-07-05')->json('disbursement_vouchers'), 'id'));
        $this->assertSame([$cashDraft['id']], array_column($this->sendAs($this->accountantToken, 'GET', $listUrl.'?search=water')->json('disbursement_vouchers'), 'id'));
        $this->assertSame([$approved['id']], array_column($this->sendAs($this->accountantToken, 'GET', $listUrl.'?search=INV-77')->json('disbursement_vouchers'), 'id'));
        $this->assertSame([$approved['id']], array_column($this->sendAs($this->accountantToken, 'GET', $listUrl.'?search='.$approved['voucher_number'])->json('disbursement_vouchers'), 'id'));
        $this->sendAs($this->accountantToken, 'GET', $listUrl.'?status=gone')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_show_returns_404_for_an_unknown_voucher(): void
    {
        $this->sendAs($this->accountantToken, 'GET', self::VOUCHERS_URL.'/999999')->assertNotFound();
    }

    public function test_the_can_flags_follow_the_status(): void
    {
        $payeeId = $this->createPayee()['id'];
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payeeId))->assertCreated()->json('disbursement_voucher');
        $approved = $this->createApprovedVoucher();
        $released = $this->createReleasedVoucher();
        $cancelled = $this->cancelVoucher($this->createApprovedVoucher()['id'])->assertOk()->json('disbursement_voucher');
        $voided = $this->voidVoucher($this->createReleasedVoucher()['id'])->assertOk()->json('disbursement_voucher');
        $expectedFlags = [
            [$draft, ['can_edit' => true, 'can_approve' => true, 'can_release' => false, 'can_cancel' => true, 'can_void' => false]],
            [$approved, ['can_edit' => false, 'can_approve' => false, 'can_release' => true, 'can_cancel' => true, 'can_void' => false]],
            [$released, ['can_edit' => false, 'can_approve' => false, 'can_release' => false, 'can_cancel' => false, 'can_void' => true]],
            [$cancelled, ['can_edit' => false, 'can_approve' => false, 'can_release' => false, 'can_cancel' => false, 'can_void' => false]],
            [$voided, ['can_edit' => false, 'can_approve' => false, 'can_release' => false, 'can_cancel' => false, 'can_void' => false]],
        ];

        foreach ($expectedFlags as [$voucher, $flags]) {
            $this->assertSame($flags, $this->pickFlags($this->fetchVoucherAs($this->secondAdminToken, $voucher['id'])), $voucher['status']);
        }
    }

    #[DataProvider('provideReleaseDateEdges')]
    public function test_release_date_edges(string $releaseDate, int $expectedStatus): void
    {
        $approved = $this->createApprovedVoucher();

        $response = $this->releaseVoucher($approved['id'], ['release_date' => $releaseDate, 'check_number' => 'CHK-1', 'check_date' => $releaseDate])->assertStatus($expectedStatus);

        if ($expectedStatus === 422) {
            $response->assertJsonValidationErrors('release_date');
        }
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('provideMissingMethodDetails')]
    public function test_release_requires_method_details(string $method, array $fields, string $missingField): void
    {
        $approved = $this->createApprovedVoucher(['payment_method' => $method]);

        $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE, ...$fields])->assertUnprocessable()->assertJsonValidationErrors($missingField);
        $this->assertSame('approved', DisbursementVoucher::findOrFail($approved['id'])->status);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    #[DataProvider('provideBadVoidReasons')]
    public function test_void_rejects_bad_reason(array $fields): void
    {
        $released = $this->createReleasedVoucher();

        $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$released['id'].'/void', $fields)->assertUnprocessable()->assertJsonValidationErrors('void_reason');
        $this->assertSame('released', DisbursementVoucher::findOrFail($released['id'])->status);
    }

    private function countVoucherEntries(int $voucherId): int
    {
        return $this->findVoucherEntry($voucherId) === null ? 0 : 1;
    }
}
