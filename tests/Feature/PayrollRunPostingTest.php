<?php

namespace Tests\Feature;

use App\Http\Controllers\JournalEntryController;
use App\Models\JournalEntry;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class PayrollRunPostingTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_e1_posts_one_entry_with_the_gross_tax_and_net_pay(): void
    {
        $run = $this->createPostedE1Run();

        $entry = $this->findRunEntry($run);
        $this->assertSame(['2100' => ['0.00', '687.45'], '2130' => ['0.00', '14312.55'], '5010' => ['15000.00', '0.00']], $this->mapEntryByCode($entry));
        $this->assertSame(['posted', 'JV-000001', '2030-09-13', 'payroll_run'], [$run->status, $entry->number, $entry->entry_date->toDateString(), $entry->source]);
        $this->assertSame($entry->id, $run->journal_entry_id);
        $this->assertNotNull($run->posted_at);
        $this->assertSame('PR-000001', $entry->reference);
        $this->assertSame('Payroll PR-000001 — pay date 2030-09-13', $entry->description);
        $this->assertSame(PayPeriod::STATUS_IN_PAYROLL, $run->payPeriod->status);
        $this->actAsAdmin()->getJson(self::JOURNAL_ENTRIES_URL.'/'.$entry->id)->assertOk()
            ->assertJsonPath('journal_entry.source_link', ['type' => 'payroll_run', 'id' => $run->id])
            ->assertJsonPath('journal_entry.can_reverse', false);
    }

    public function test_e1_and_e10_together_post_the_deductions_on_their_own_accounts(): void
    {
        $this->createFullFortnightEmployee();
        $run = $this->createPostedRun($this->createIndebtedEmployee()->id);

        $this->assertSame([
            '1120' => ['0.00', '1800.00'],
            '2100' => ['0.00', '687.45'],
            '2120' => ['0.00', '200.00'],
            '2130' => ['0.00', '14312.55'],
            '5010' => ['17000.00', '0.00'],
        ], $this->mapEntryByCode($this->findRunEntry($run)));
    }

    public function test_e2_the_second_run_posts_the_contributions_and_the_employer_expense(): void
    {
        $employee = $this->createFullFortnightEmployee();
        $this->approveRun($this->computePeriod($this->createPeriod()));
        $this->travelToManila('2030-10-02 12:00:00');
        $secondPeriod = $this->createSecondPeriod();
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-16', '2030-09-30'), ['2030-09-17', '2030-09-18', '2030-09-19']));
        $this->logFullDays($employee, ['2030-09-18'], '08:20:00');
        $this->logFullDays($employee, ['2030-09-19'], '07:30:00', '18:30:00');
        $this->approveOvertime($employee, '2030-09-19', '2.00');
        $secondRun = $this->computePeriod($secondPeriod);

        $this->approveViaApi($secondRun)->assertOk()->assertJsonPath('payroll_run.status', 'posted');

        $this->assertSame([
            '2100' => ['0.00', '173.12'],
            '2110' => ['0.00', '6128.85'],
            '2130' => ['0.00', '11397.99'],
            '5010' => ['13908.04', '0.00'],
            '5020' => ['3791.92', '0.00'],
        ], $this->mapEntryByCode($this->findRunEntry($secondRun)));
    }

    public function test_e5_a_true_up_posts_the_refunded_contributions_on_the_debit_side(): void
    {
        $this->setTimings('first');
        $employee = $this->createPaidEmployee('hourly', '120.00');
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-13']));
        $this->logFullDays($employee, ['2030-09-13'], '07:30:00', '15:00:00');
        $this->approveLeave($employee, '2030-09-12');
        $this->approveRun($this->computePeriod($this->createPeriod()));
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));
        $secondRun = $this->computePeriod($this->createSecondPeriod());

        $this->approveViaApi($secondRun)->assertOk();

        $this->assertSame([
            '2100' => ['0.00', '32.33'],
            '2110' => ['195.00', '0.00'],
            '2130' => ['0.00', '10600.17'],
            '5010' => ['10560.00', '0.00'],
            '5020' => ['0.00', '122.50'],
        ], $this->mapEntryByCode($this->findRunEntry($secondRun)));
    }

    public function test_e10_posts_what_was_collected_and_never_the_deferred_loan_amount(): void
    {
        $run = $this->createPostedE10Run();

        $entryAmounts = collect($this->mapEntryByCode($this->findRunEntry($run)))->flatten()->all();

        $this->assertSame(['1120' => ['0.00', '1800.00'], '2120' => ['0.00', '200.00'], '5010' => ['2000.00', '0.00']], $this->mapEntryByCode($this->findRunEntry($run)));
        $this->assertNotContains('800.00', $entryAmounts);
    }

    public function test_c12_a_run_with_only_zero_net_lines_is_paid_at_posting_with_no_net_pay_line(): void
    {
        $run = $this->createPostedE10Run();

        $this->assertSame('paid', $run->status);
        $this->assertNotNull($run->paid_at);
        $this->assertArrayNotHasKey('2130', $this->mapEntryByCode($this->findRunEntry($run)));
        $this->assertSame(PayPeriod::STATUS_PAID, $run->payPeriod->status);
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()
            ->assertJsonPath('payroll_run.status', 'paid')
            ->assertJsonPath('payroll_run.can_record_payment', false)
            ->assertJsonPath('payroll_run.can_download_bank_file', false);
    }

    public function test_no_employee_name_or_number_reaches_a_run_or_payment_entry(): void
    {
        $employee = $this->createFullFortnightEmployee();
        $run = $this->createPostedRun();
        $this->recordRunPayment($run)->assertCreated();

        $entries = JournalEntry::whereIn('source', [JournalEntry::SOURCE_PAYROLL_RUN, JournalEntry::SOURCE_PAYROLL_PAYMENT])->with('lines')->get();

        $this->assertCount(2, $entries);
        $this->assertSame('Payroll payment PR-000001 — 2030-09-20', $entries->firstWhere('source', 'payroll_payment')->description);

        foreach ($entries as $entry) {
            $entryText = implode(' ', [$entry->description, $entry->reference, ...$entry->lines->pluck('memo')->all()]);

            $this->assertStringNotContainsString($employee->last_name, $entryText);
            $this->assertStringNotContainsString($employee->first_name, $entryText);
            $this->assertStringNotContainsString($employee->employee_no, $entryText);
        }
    }

    public function test_a_payroll_entry_cannot_be_reversed(): void
    {
        $entry = $this->findRunEntry($this->createPostedE1Run());

        $this->actAsAdmin()->postJson(self::JOURNAL_ENTRIES_URL.'/'.$entry->id.'/reverse', ['entry_date' => '2030-09-20', 'reason' => 'Mistake'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.entry.0', JournalEntryController::BILLING_LOCKED_MESSAGE);
    }

    public function test_e14_an_off_cycle_run_posts_with_no_pay_period(): void
    {
        $employee = $this->createFullFortnightEmployee();
        $this->approveRun($this->computePeriod($this->createPeriod()));
        $runId = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => [$employee->id]])->assertCreated()->json('payroll_run.id');
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '5000.00', 'reason' => 'Off-cycle'])->assertCreated();
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/compute')->assertOk();
        $offCycleRun = PayrollRun::findOrFail($runId);

        $this->approveViaApi($offCycleRun)->assertOk()->assertJsonPath('payroll_run.status', 'posted');

        $this->assertSame(['2100' => ['0.00', '916.65'], '2130' => ['0.00', '4083.35'], '5010' => ['5000.00', '0.00']], $this->mapEntryByCode($this->findRunEntry($offCycleRun)));
        $this->assertNull($offCycleRun->refresh()->pay_period_id);
    }
}
