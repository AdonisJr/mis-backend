<?php

namespace Tests\Feature;

use App\Models\DisbursementVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class CheckRegisterTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    private const TOTAL_KEYS = ['voucher_count', 'gross_amount', 'withholding_tax_amount', 'net_amount'];

    /**
     * @return array<string, array{array<string, string>, int}>
     */
    public static function provideDateEdges(): array
    {
        return [
            'from is the release day' => [['from' => '2030-07-12', 'to' => '2030-07-31'], 1],
            'to is the release day' => [['from' => '2030-07-01', 'to' => '2030-07-12'], 1],
            'to is the day before' => [['from' => '2030-07-01', 'to' => '2030-07-11'], 0],
        ];
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function provideBadInput(): array
    {
        return [
            'bad month' => [['from' => '2030-13-01'], 'from'],
            'to before from' => [['from' => '2030-07-10', 'to' => '2030-07-01'], 'to'],
            'bad method' => [['payment_method' => 'gcash'], 'payment_method'],
            'bad source account' => [['source_account_id' => 'abc'], 'source_account_id'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function fetchRegister(array $query = []): array
    {
        return $this->sendAs($this->accountantToken, 'GET', self::CHECK_REGISTER_URL.'?'.http_build_query($query))->assertOk()->json('check_register');
    }

    public function test_rows_hold_released_and_voided_vouchers_only_in_order(): void
    {
        $first = $this->createReleasedVoucher();
        $voided = $this->createReleasedVoucher();
        $this->voidVoucher($voided['id'])->assertOk();
        $this->createApprovedVoucher();
        $draftPayee = $this->createPayee(['name' => 'Draft Payee']);
        $this->createDraft($this->accountantToken, $this->buildVoucherPayload($draftPayee['id']))->assertCreated();
        $this->cancelVoucher($this->createApprovedVoucher()['id'])->assertOk();

        $register = $this->fetchRegister();

        $this->assertSame([$first['id'], $voided['id']], array_column($register['rows'], 'id'));
        $this->assertSame(self::REGISTER_ROW_KEYS, array_keys($register['rows'][0]));
        $this->assertSame(['id', 'name'], array_keys($register['rows'][0]['payee']));
        $this->assertSame(['id', 'code', 'name'], array_keys($register['rows'][0]['source_account']));
        $this->assertSame(['released', 'voided'], array_column($register['rows'], 'status'));
        $this->assertNull($register['rows'][0]['voided_at']);
        $this->assertNotNull($register['rows'][1]['voided_at']);
        $this->assertSame(['CHK-1001', self::RELEASE_DATE, '12500.00', '200.00', '12300.00'], [$register['rows'][0]['check_number'], $register['rows'][0]['check_date'], $register['rows'][0]['gross_amount'], $register['rows'][0]['withholding_tax_amount'], $register['rows'][0]['net_amount']]);
        $this->assertSame(['from', 'to', 'rows', 'totals_by_source_account', 'totals'], array_keys($register));
    }

    public function test_totals_by_source_account_exclude_voided_vouchers(): void
    {
        $this->createReleasedVoucher();
        $this->createReleasedVoucher();
        $this->voidVoucher($this->createReleasedVoucher()['id'])->assertOk();
        $cashApproved = $this->createApprovedVoucher(['payment_method' => 'cash', 'withholding_tax_amount' => null]);
        $this->releaseVoucher($cashApproved['id'], ['release_date' => self::RELEASE_DATE])->assertOk();

        $register = $this->fetchRegister();

        $this->assertSame(['1010', '1020'], array_column(array_column($register['totals_by_source_account'], 'source_account'), 'code'));
        $this->assertSame(['source_account', ...self::TOTAL_KEYS], array_keys($register['totals_by_source_account'][0]));
        $this->assertSame([1, '12500.00', '0.00', '12500.00'], array_values(array_diff_key($register['totals_by_source_account'][0], ['source_account' => 1])));
        $this->assertSame([2, '25000.00', '400.00', '24600.00'], array_values(array_diff_key($register['totals_by_source_account'][1], ['source_account' => 1])));
        $this->assertSame(self::TOTAL_KEYS, array_keys($register['totals']));
        $this->assertSame([3, '37500.00', '400.00', '37100.00'], array_values($register['totals']));
        $this->assertCount(4, $register['rows']);
    }

    public function test_the_register_filters_by_source_account_and_payment_method(): void
    {
        $this->createReleasedVoucher();
        $cashApproved = $this->createApprovedVoucher(['payment_method' => 'cash']);
        $this->releaseVoucher($cashApproved['id'], ['release_date' => self::RELEASE_DATE])->assertOk();

        $this->assertSame([$cashApproved['id']], array_column($this->fetchRegister(['payment_method' => 'cash'])['rows'], 'id'));
        $this->assertCount(1, $this->fetchRegister(['source_account_id' => (string) $this->findAccountByCode('1020')->id])['rows']);
        $this->assertSame([], $this->fetchRegister(['payment_method' => 'bank_transfer'])['rows']);
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('provideDateEdges')]
    public function test_register_date_edges(array $query, int $expectedRows): void
    {
        $this->createReleasedVoucher();

        $this->assertCount($expectedRows, $this->fetchRegister($query)['rows']);
    }

    public function test_the_register_defaults_to_this_year(): void
    {
        $this->createReleasedVoucher();

        $register = $this->fetchRegister();

        $this->assertSame(['2030-01-01', self::TODAY], [$register['from'], $register['to']]);
        $this->assertSame(1, $register['totals']['voucher_count']);
        $this->assertSame(0, DisbursementVoucher::where('status', 'draft')->count());
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('provideBadInput')]
    public function test_register_rejects_bad_input(array $query, string $errorField): void
    {
        $this->sendAs($this->accountantToken, 'GET', self::CHECK_REGISTER_URL.'?'.http_build_query($query))->assertUnprocessable()->assertJsonValidationErrors($errorField);
    }
}
