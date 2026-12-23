<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\PayPeriod;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\PostingMapping;
use App\Support\PayrollPaymentRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class PayrollPaymentTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    private const NET_PAY = '14312.55';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // two E1 employees, so the run has two payable lines of 14312.55
    private function createPostedRunOfTwo(): PayrollRun
    {
        $this->createFullFortnightEmployee();
        $this->createFullFortnightEmployee();

        return $this->createPostedRun();
    }

    /** @return list<int> */
    private function listLineIds(PayrollRun $run): array
    {
        return $run->lines()->orderBy('id')->pluck('id')->all();
    }

    private function findPaymentEntry(PayrollPayment $payment): ?JournalEntry
    {
        return JournalEntry::originalsFor(JournalEntry::buildForSource($payment))->first();
    }

    public function test_a_whole_run_payment_pays_every_line_and_posts_one_entry_to_the_default_bank_account(): void
    {
        $run = $this->createPostedE1Run();

        $response = $this->recordRunPayment($run)->assertCreated();

        $this->assertSame(self::RUN_KEYS, array_keys($response->json('payroll_run')));
        $response->assertJsonPath('payroll_run.status', 'paid')->assertJsonPath('payroll_run.can_record_payment', false);
        $payment = PayrollPayment::sole();
        $this->assertSame(['run', 1, self::NET_PAY, self::PAYMENT_DATE, $run->id], [$payment->scope, $payment->line_count, $payment->amount, $payment->payment_date->toDateString(), $payment->payroll_run_id]);
        $this->assertSame('1020', $payment->bankAccount->code);
        $this->assertSame(['paid', PayPeriod::STATUS_PAID], [$run->refresh()->status, $run->payPeriod->status]);
        $this->assertSame([$payment->id, self::PAYMENT_DATE], [$run->lines()->value('payroll_payment_id'), $run->lines()->first()->paid_on->toDateString()]);
        $entry = $this->findPaymentEntry($payment);
        $this->assertSame(['1020' => ['0.00', self::NET_PAY], '2130' => [self::NET_PAY, '0.00']], $this->mapEntryByCode($entry));
        $this->assertSame([self::PAYMENT_DATE, 'PR-000001', 'payroll_payment'], [$entry->entry_date->toDateString(), $entry->reference, $entry->source]);
    }

    public function test_a_chosen_bank_account_and_reference_are_kept(): void
    {
        $run = $this->createPostedE1Run();

        $this->recordRunPayment($run, ['bank_account_id' => Account::where('code', '1010')->value('id'), 'bank_reference' => 'REF-001'])->assertCreated();

        $payment = PayrollPayment::sole();
        $this->assertSame(['1010', 'REF-001'], [$payment->bankAccount->code, $payment->bank_reference]);
        $this->assertSame(['1010' => ['0.00', self::NET_PAY], '2130' => [self::NET_PAY, '0.00']], $this->mapEntryByCode($this->findPaymentEntry($payment)));
    }

    public function test_a_line_payment_keeps_the_run_posted_until_the_last_line_is_paid(): void
    {
        $run = $this->createPostedRunOfTwo();
        [$firstLineId, $secondLineId] = $this->listLineIds($run);

        $this->recordLinePayment($run, [$firstLineId])->assertCreated()->assertJsonPath('payroll_run.status', 'posted')->assertJsonPath('payroll_run.can_record_payment', true);

        $firstPayment = PayrollPayment::sole();
        $this->assertSame(['lines', 1, self::NET_PAY], [$firstPayment->scope, $firstPayment->line_count, $firstPayment->amount]);
        $this->assertSame(PayPeriod::STATUS_IN_PAYROLL, $run->payPeriod->refresh()->status);

        $this->recordLinePayment($run, [$secondLineId])->assertCreated()->assertJsonPath('payroll_run.status', 'paid');

        $this->assertSame(2, PayrollPayment::count());
        $this->assertSame(PayPeriod::STATUS_PAID, $run->payPeriod->refresh()->status);
        $this->assertNotNull($run->refresh()->paid_at);
    }

    public function test_a_whole_run_payment_after_a_line_payment_pays_only_the_rest(): void
    {
        $run = $this->createPostedRunOfTwo();
        $this->recordLinePayment($run, [$this->listLineIds($run)[0]])->assertCreated();

        $this->recordRunPayment($run)->assertCreated()->assertJsonPath('payroll_run.status', 'paid');

        $secondPayment = PayrollPayment::orderByDesc('id')->first();
        $this->assertSame(['run', 1, self::NET_PAY], [$secondPayment->scope, $secondPayment->line_count, $secondPayment->amount]);
    }

    public function test_an_off_cycle_run_is_paid_with_no_period(): void
    {
        $employee = $this->createFullFortnightEmployee();
        $this->approveRun($this->computePeriod($this->createPeriod()));
        $runId = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => [$employee->id]])->assertCreated()->json('payroll_run.id');
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '5000.00', 'reason' => 'Off-cycle'])->assertCreated();
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/compute')->assertOk();
        $offCycleRun = PayrollRun::findOrFail($runId);
        $this->approveViaApi($offCycleRun)->assertOk();
        $this->travelToManila('2030-10-02 12:00:00');

        $this->recordRunPayment($offCycleRun, ['payment_date' => '2030-10-01'])->assertCreated()->assertJsonPath('payroll_run.status', 'paid');

        $this->assertSame('4083.35', PayrollPayment::sole()->amount);
        $this->assertNull($offCycleRun->refresh()->pay_period_id);
    }

    public function test_the_payment_entry_links_to_its_run(): void
    {
        $run = $this->createPostedE1Run();
        $this->recordRunPayment($run)->assertCreated();
        $entry = $this->findPaymentEntry(PayrollPayment::sole());

        $this->actAsAdmin()->getJson(self::JOURNAL_ENTRIES_URL.'/'.$entry->id)->assertOk()
            ->assertJsonPath('journal_entry.source', 'payroll_payment')
            ->assertJsonPath('journal_entry.source_link', ['type' => 'payroll_run', 'id' => $run->id])
            ->assertJsonPath('journal_entry.can_reverse', false);
    }

    public function test_a_computed_or_approved_run_cannot_record_a_payment(): void
    {
        $this->createFullFortnightEmployee();
        $run = $this->createComputedRun();

        $this->recordRunPayment($run)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollPaymentRecorder::NOT_POSTED_MESSAGE);

        $this->unmapPurpose(PostingMapping::PURPOSE_SALARIES_PAYABLE);
        $this->approveViaApi($run)->assertOk()->assertJsonPath('payroll_run.status', 'approved');

        $this->recordRunPayment($run)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollPaymentRecorder::NOT_POSTED_MESSAGE);
        $this->recordLinePayment($run, $this->listLineIds($run))->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollPaymentRecorder::NOT_POSTED_MESSAGE);
        $this->assertSame(0, PayrollPayment::count());
    }

    public function test_c1_a_whole_run_payment_submitted_twice_records_one_payment_and_one_entry(): void
    {
        $run = $this->createPostedE1Run();

        $this->recordRunPayment($run)->assertCreated();
        $this->recordRunPayment($run)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollPaymentRecorder::NOT_POSTED_MESSAGE);

        $this->assertSame(1, PayrollPayment::count());
        $this->assertSame(1, JournalEntry::where('source', JournalEntry::SOURCE_PAYROLL_PAYMENT)->count());
    }

    public function test_c2_a_foreign_or_already_paid_line_is_refused_and_nothing_is_touched(): void
    {
        $run = $this->createPostedRunOfTwo();
        [$firstLineId, $secondLineId] = $this->listLineIds($run);
        $this->recordLinePayment($run, [$firstLineId])->assertCreated();
        $foreignLineId = PayrollRunLine::factory()->create(['net_pay' => self::NET_PAY])->id;
        $badCases = ['already paid' => [$firstLineId, $secondLineId], 'another run' => [$secondLineId, $foreignLineId]];

        foreach ($badCases as $caseName => $lineIds) {
            $this->recordLinePayment($run, $lineIds)->assertUnprocessable()->assertJsonPath('errors.line_ids.0', PayrollPaymentRecorder::LINES_UNAVAILABLE_MESSAGE);
        }

        $this->assertSame(1, PayrollPayment::count());
        $this->assertNull(PayrollRunLine::findOrFail($secondLineId)->payroll_payment_id);
        $this->assertSame('posted', $run->refresh()->status);
    }

    public function test_c14_the_payment_date_runs_from_the_pay_date_to_today(): void
    {
        $run = $this->createPostedRunOfTwo();
        [$firstLineId, $secondLineId] = $this->listLineIds($run);

        $this->recordLinePayment($run, [$firstLineId], ['payment_date' => '2030-09-12'])->assertUnprocessable()->assertJsonPath('errors.payment_date.0', PayrollPaymentRecorder::BEFORE_PAY_DATE_MESSAGE);
        $this->recordLinePayment($run, [$firstLineId], ['payment_date' => '2030-09-21'])->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->recordLinePayment($run, [$firstLineId], ['payment_date' => self::PAY_DATE])->assertCreated();
        $this->recordLinePayment($run, [$secondLineId], ['payment_date' => self::PAYMENT_DATE])->assertCreated();

        $this->assertSame([self::PAY_DATE, self::PAYMENT_DATE], PayrollPayment::orderBy('id')->get()->map(fn (PayrollPayment $payment) => $payment->payment_date->toDateString())->all());
    }

    public function test_the_payment_input_is_validated(): void
    {
        $run = $this->createPostedRunOfTwo();
        $lineId = $this->listLineIds($run)[0];
        $inactiveAccount = Account::where('code', '1010')->firstOrFail();
        $inactiveAccount->forceFill(['is_active' => false])->save();
        $invalidCases = [
            'missing date' => [['payment_date' => null], 'payment_date'],
            'bad date' => [['payment_date' => '20/09/2030'], 'payment_date'],
            'inactive account' => [['bank_account_id' => $inactiveAccount->id], 'bank_account_id'],
            'expense account' => [['bank_account_id' => Account::where('code', '5010')->value('id')], 'bank_account_id'],
            'unknown account' => [['bank_account_id' => 999999], 'bank_account_id'],
            'long reference' => [['bank_reference' => str_repeat('R', 51)], 'bank_reference'],
        ];

        foreach ($invalidCases as $caseName => [$overrides, $errorKey]) {
            $this->recordRunPayment($run, $overrides)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }

        $lineCases = ['empty line ids' => [[], 'line_ids'], 'duplicate ids' => [[$lineId, $lineId], 'line_ids.1'], 'unknown id' => [[999999], 'line_ids.0']];

        foreach ($lineCases as $caseName => [$lineIds, $errorKey]) {
            $this->recordLinePayment($run, $lineIds)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }

        $this->assertSame(0, PayrollPayment::count());
    }

    public function test_without_a_cash_in_bank_mapping_the_bank_account_must_be_chosen(): void
    {
        $run = $this->createPostedE1Run();
        $this->unmapPurpose(PostingMapping::PURPOSE_CASH_IN_BANK);

        $this->recordRunPayment($run)->assertUnprocessable()->assertJsonPath('errors.bank_account_id.0', 'Choose a bank account: none is mapped to Cash in bank.');
        $this->assertSame(0, PayrollPayment::count());
    }

    public function test_the_detail_lists_the_payments_and_marks_the_paid_lines(): void
    {
        $run = $this->createPostedRunOfTwo();
        [$firstLineId, $secondLineId] = $this->listLineIds($run);
        $this->recordLinePayment($run, [$firstLineId], ['bank_reference' => 'REF-9'])->assertCreated();

        $detail = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->json('payroll_run');

        $this->assertCount(1, $detail['payments']);
        $this->assertSame(self::PAYMENT_KEYS, array_keys($detail['payments'][0]));
        $this->assertSame(['id', 'code', 'name'], array_keys($detail['payments'][0]['bank_account']));
        $this->assertSame(['id', 'name'], array_keys($detail['payments'][0]['recorded_by']));
        $this->assertSame(['lines', self::PAYMENT_DATE, '1020', 'REF-9', 1, self::NET_PAY], [
            $detail['payments'][0]['scope'], $detail['payments'][0]['payment_date'], $detail['payments'][0]['bank_account']['code'],
            $detail['payments'][0]['bank_reference'], $detail['payments'][0]['line_count'], $detail['payments'][0]['amount'],
        ]);
        $this->assertSame(self::RUN_LINE_KEYS, array_keys($detail['lines'][0]));
        $linesById = collect($detail['lines'])->keyBy('id');
        $this->assertSame([true, self::PAYMENT_DATE, false, null], [$linesById[$firstLineId]['is_paid'], $linesById[$firstLineId]['paid_on'], $linesById[$secondLineId]['is_paid'], $linesById[$secondLineId]['paid_on']]);
    }
}
