<?php

namespace Tests\Feature;

use App\Http\Controllers\PayeeController;
use App\Http\Requests\StoreDisbursementVoucherRequest;
use App\Models\Payee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class PayeeDeactivationTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
    }

    private function deactivatePayee(int $payeeId): void
    {
        $this->sendAs($this->accountantToken, 'PUT', self::PAYEES_URL.'/'.$payeeId.'/deactivate')->assertOk();
    }

    public function test_an_unused_payee_can_be_deleted(): void
    {
        $payee = $this->createPayee();

        $this->sendAs($this->accountantToken, 'DELETE', self::PAYEES_URL.'/'.$payee['id'])->assertNoContent();

        $this->assertSame(0, Payee::count());
    }

    public function test_used_payee_cannot_be_deleted(): void
    {
        $payee = $this->createPayee();
        $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated();

        $this->sendAs($this->accountantToken, 'DELETE', self::PAYEES_URL.'/'.$payee['id'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => PayeeController::USED_DELETE_MESSAGE]);
        $this->assertSame(1, Payee::count());
    }

    public function test_a_payee_used_only_by_a_cancelled_voucher_still_cannot_be_deleted(): void
    {
        $payee = $this->createPayee();
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated()->json('disbursement_voucher');
        $this->cancelVoucher($draft['id'])->assertOk();

        $this->sendAs($this->accountantToken, 'DELETE', self::PAYEES_URL.'/'.$payee['id'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => PayeeController::USED_DELETE_MESSAGE]);
    }

    public function test_deactivate_turns_the_payee_off(): void
    {
        $payee = $this->createPayee();

        $this->sendAs($this->accountantToken, 'PUT', self::PAYEES_URL.'/'.$payee['id'].'/deactivate')
            ->assertOk()
            ->assertJsonPath('payee.is_active', false);
    }

    public function test_reactivate_turns_the_payee_back_on(): void
    {
        $payee = $this->createPayee();
        $this->deactivatePayee($payee['id']);

        $this->sendAs($this->accountantToken, 'PUT', self::PAYEES_URL.'/'.$payee['id'].'/reactivate')
            ->assertOk()
            ->assertJsonPath('payee.is_active', true);
    }

    public function test_an_inactive_payee_is_refused_on_a_new_voucher(): void
    {
        $payee = $this->createPayee();
        $this->deactivatePayee($payee['id']);

        $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payee_id' => StoreDisbursementVoucherRequest::PAYEE_INACTIVE_MESSAGE]);
    }

    public function test_a_draft_keeps_its_inactive_payee_on_update(): void
    {
        $payee = $this->createPayee();
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated()->json('disbursement_voucher');
        $this->deactivatePayee($payee['id']);

        $this->sendAs($this->accountantToken, 'PUT', self::VOUCHERS_URL.'/'.$draft['id'], $this->buildVoucherPayload($payee['id'], ['particulars' => 'Edited']))
            ->assertOk()
            ->assertJsonPath('disbursement_voucher.particulars', 'Edited')
            ->assertJsonPath('disbursement_voucher.payee.is_active', false);
    }

    public function test_the_list_reports_whether_each_payee_is_used(): void
    {
        $usedPayee = $this->createPayee(['name' => 'Used Payee']);
        $this->createPayee(['name' => 'Unused Payee']);
        $this->createDraft($this->accountantToken, $this->buildVoucherPayload($usedPayee['id']))->assertCreated();

        $response = $this->sendAs($this->accountantToken, 'GET', self::PAYEES_URL)->assertOk();

        $this->assertSame(['Unused Payee' => false, 'Used Payee' => true], array_column($response->json('payees'), 'is_used', 'name'));
    }

    public function test_delete_returns_404_for_an_unknown_payee(): void
    {
        $this->sendAs($this->accountantToken, 'DELETE', self::PAYEES_URL.'/999999')->assertNotFound();
    }
}
