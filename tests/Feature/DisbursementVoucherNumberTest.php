<?php

namespace Tests\Feature;

use App\Models\DisbursementVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class DisbursementVoucherNumberTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    private const SERIES = 'disbursement_voucher';

    private int $payeeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
        $this->payeeId = $this->createPayee()['id'];
    }

    /** @return array<string, mixed> */
    private function createNewDraft(): array
    {
        return $this->createDraft($this->accountantToken, $this->buildVoucherPayload($this->payeeId))->assertCreated()->json('disbursement_voucher');
    }

    private function readLastNumber(): ?int
    {
        $lastNumber = DB::table('receipt_counters')->where('series', self::SERIES)->value('last_number');

        return $lastNumber === null ? null : (int) $lastNumber;
    }

    public function test_numbers_follow_approval_order_not_creation_order(): void
    {
        $firstDraft = $this->createNewDraft();
        $secondDraft = $this->createNewDraft();

        $secondApproved = $this->approveAs($this->secondAdminToken, $secondDraft['id'])->assertOk()->json('disbursement_voucher');
        $firstApproved = $this->approveAs($this->secondAdminToken, $firstDraft['id'])->assertOk()->json('disbursement_voucher');

        $this->assertSame('DV-000001', $secondApproved['voucher_number']);
        $this->assertSame('DV-000002', $firstApproved['voucher_number']);
    }

    public function test_drafts_consume_no_number(): void
    {
        $this->createNewDraft();
        $this->createNewDraft();

        $this->assertNull($this->readLastNumber());
    }

    public function test_refused_approval_consumes_no_number(): void
    {
        $draft = $this->createDraft($this->adminToken, $this->buildVoucherPayload($this->payeeId))->assertCreated()->json('disbursement_voucher');

        $this->approveAs($this->adminToken, $draft['id'])->assertUnprocessable();

        $this->assertNull($this->readLastNumber());
    }

    public function test_dv_numbers_stay_gapless_when_approval_rolls_back(): void
    {
        $draft = $this->createNewDraft();
        DisbursementVoucher::saving(function (): void {
            throw new RuntimeException('Forced failure after the number was allocated');
        });
        $this->withoutExceptionHandling();

        try {
            $this->approveAs($this->secondAdminToken, $draft['id']);
            $this->fail('The forced failure should have surfaced');
        } catch (RuntimeException) {
            $this->assertNull($this->readLastNumber());
        }

        DisbursementVoucher::flushEventListeners();
        $this->withExceptionHandling();

        $approved = $this->approveAs($this->secondAdminToken, $draft['id'])->assertOk()->json('disbursement_voucher');

        $this->assertSame('DV-000001', $approved['voucher_number']);
    }

    public function test_a_cancelled_approved_voucher_keeps_its_number_and_the_next_approval_takes_the_next(): void
    {
        $firstApproved = $this->approveAs($this->secondAdminToken, $this->createNewDraft()['id'])->assertOk()->json('disbursement_voucher');
        $this->cancelVoucher($firstApproved['id'])->assertOk();

        $nextApproved = $this->approveAs($this->secondAdminToken, $this->createNewDraft()['id'])->assertOk()->json('disbursement_voucher');

        $this->assertSame('DV-000001', DisbursementVoucher::findOrFail($firstApproved['id'])->voucher_number);
        $this->assertSame('DV-000002', $nextApproved['voucher_number']);
    }
}
