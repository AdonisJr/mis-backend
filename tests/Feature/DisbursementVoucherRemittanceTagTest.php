<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class DisbursementVoucherRemittanceTagTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
    }

    /**
     * @param  array<string, mixed>  $firstLineFields
     * @return array<string, mixed>
     */
    private function buildTaggedPayload(int $payeeId, array $firstLineFields): array
    {
        $payload = $this->buildVoucherPayload($payeeId);
        $payload['lines'][0] = [...$payload['lines'][0], ...$firstLineFields];

        return $payload;
    }

    public function test_create_stores_and_returns_the_tags(): void
    {
        $payeeId = $this->createPayee()['id'];

        $voucher = $this->createDraft($this->accountantToken, $this->buildTaggedPayload($payeeId, ['remittance_agency' => 'sss', 'remittance_month' => '2030-06']))
            ->assertCreated()->json('disbursement_voucher');

        $this->assertSame(self::VOUCHER_LINE_KEYS, array_keys($voucher['lines'][0]));
        $this->assertSame(['sss', '2030-06', null, null], [$voucher['lines'][0]['remittance_agency'], $voucher['lines'][0]['remittance_month'], $voucher['lines'][1]['remittance_agency'], $voucher['lines'][1]['remittance_month']]);
    }

    public function test_a_tag_with_only_one_of_the_two_fields_is_refused(): void
    {
        $payeeId = $this->createPayee()['id'];

        $this->createDraft($this->accountantToken, $this->buildTaggedPayload($payeeId, ['remittance_agency' => 'bir']))
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.remittance_month');
        $this->createDraft($this->accountantToken, $this->buildTaggedPayload($payeeId, ['remittance_month' => '2030-06']))
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.remittance_agency');
    }

    public function test_an_unknown_agency_or_an_impossible_month_is_refused(): void
    {
        $payeeId = $this->createPayee()['id'];
        $invalidCases = [
            'unknown agency' => [['remittance_agency' => 'gsis', 'remittance_month' => '2030-06'], 'lines.0.remittance_agency'],
            'month 13' => [['remittance_agency' => 'sss', 'remittance_month' => '2091-13'], 'lines.0.remittance_month'],
            'full date' => [['remittance_agency' => 'sss', 'remittance_month' => '2030-06-01'], 'lines.0.remittance_month'],
        ];

        foreach ($invalidCases as $caseName => [$tagFields, $errorKey]) {
            $this->createDraft($this->accountantToken, $this->buildTaggedPayload($payeeId, $tagFields))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }
    }

    public function test_an_update_replaces_the_tags_and_an_omitted_tag_becomes_null(): void
    {
        $payee = $this->createPayee();
        $draft = $this->createDraft($this->accountantToken, $this->buildTaggedPayload($payee['id'], ['remittance_agency' => 'sss', 'remittance_month' => '2030-06']))->assertCreated()->json('disbursement_voucher');

        $updated = $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$draft['id'], $this->buildVoucherPayload($payee['id']))
            ->assertOk()->json('disbursement_voucher');

        $this->assertSame([null, null], [$updated['lines'][0]['remittance_agency'], $updated['lines'][0]['remittance_month']]);
    }
}
