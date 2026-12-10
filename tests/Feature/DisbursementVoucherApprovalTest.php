<?php

namespace Tests\Feature;

use App\Http\Controllers\DisbursementVoucherController;
use App\Models\DisbursementVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class DisbursementVoucherApprovalTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    private int $payeeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
        $this->payeeId = $this->createPayee()['id'];
    }

    public function test_an_accountant_cannot_approve(): void
    {
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($this->payeeId))->assertCreated()->json('disbursement_voucher');

        $this->approveAs($this->accountantToken, $draft['id'])->assertForbidden()->assertExactJson(['message' => 'Unauthorized']);

        $this->assertSame('draft', DisbursementVoucher::findOrFail($draft['id'])->status);
    }

    public function test_the_preparer_admin_cannot_approve_their_own_voucher(): void
    {
        $draft = $this->createDraft($this->adminToken, $this->buildVoucherPayload($this->payeeId))->assertCreated()->json('disbursement_voucher');

        $this->approveAs($this->adminToken, $draft['id'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approver' => DisbursementVoucherController::SELF_APPROVAL_MESSAGE]);

        $this->assertSame('draft', DisbursementVoucher::findOrFail($draft['id'])->status);
    }

    public function test_another_admin_approves_and_the_number_is_issued(): void
    {
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($this->payeeId))->assertCreated()->json('disbursement_voucher');

        $approved = $this->approveAs($this->secondAdminToken, $draft['id'])->assertOk()->json('disbursement_voucher');

        $this->assertSame('approved', $approved['status']);
        $this->assertSame('DV-000001', $approved['voucher_number']);
        $this->assertSame(['id', 'name'], array_keys($approved['approved_by']));
        $this->assertNotNull($approved['approved_at']);
        $this->assertSame(DisbursementVoucher::findOrFail($draft['id'])->approved_by, $approved['approved_by']['id']);
    }

    public function test_can_approve_is_true_only_for_another_admin(): void
    {
        $draft = $this->createDraft($this->adminToken, $this->buildVoucherPayload($this->payeeId))->assertCreated()->json('disbursement_voucher');
        $showUrl = self::VOUCHERS_URL.'/'.$draft['id'];

        $this->assertTrue($this->sendAs($this->secondAdminToken, 'GET', $showUrl)->json('disbursement_voucher.can_approve'));
        $this->assertFalse($this->sendAs($this->adminToken, 'GET', $showUrl)->json('disbursement_voucher.can_approve'));
        $this->assertFalse($this->sendAs($this->accountantToken, 'GET', $showUrl)->json('disbursement_voucher.can_approve'));
    }

    public function test_approving_twice_is_refused(): void
    {
        $draft = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($this->payeeId))->assertCreated()->json('disbursement_voucher');
        $this->approveAs($this->secondAdminToken, $draft['id'])->assertOk();

        $this->approveAs($this->secondAdminToken, $draft['id'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => DisbursementVoucherController::NOT_DRAFT_MESSAGE]);

        $this->assertSame('DV-000001', DisbursementVoucher::findOrFail($draft['id'])->voucher_number);
        $this->assertSame(1, (int) \DB::table('receipt_counters')->where('series', 'disbursement_voucher')->value('last_number'));
    }
}
