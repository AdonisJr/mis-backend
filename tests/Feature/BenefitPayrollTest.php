<?php

namespace Tests\Feature;

use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\BenefitPlanRate;
use App\Models\ContributionTiming;
use App\Models\Employee;
use App\Models\PayItemType;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Support\PayrollRunApproval;
use App\Support\PayrollRunContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitPayrollTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return Collection<int, PayrollRunItem> */
    private function listBenefitItems(PayrollRun $run, Employee $employee): Collection
    {
        return $this->findLine($run, $employee)->items->where('source', PayrollRunItem::SOURCE_BENEFIT)->values();
    }

    private function createCoveredEmployee(array $enrollmentFields = []): Employee
    {
        $employee = $this->createFullFortnightEmployee();
        $this->enrollWithDependents($employee, 2)->forceFill($enrollmentFields)->save();

        return $employee;
    }

    public function test_an_enrolled_employee_gets_the_deduction_and_the_employer_cost(): void
    {
        $employee = $this->createCoveredEmployee();

        $line = $this->findLine($this->createComputedRun(), $employee);

        $items = $line->items->where('source', 'benefit')->values();
        $this->assertSame(
            [['deduction', 'BENEFIT_PREMIUM', 'Benefit premium', '780.00', 'Maxicare — Gold'], ['employer_cost', 'BENEFIT_PREMIUM', 'Benefit premium (employer)', '1170.00', 'Maxicare — Gold']],
            $items->map(fn (PayrollRunItem $item) => [$item->kind, $item->code, $item->name, $item->amount, $item->remarks])->all(),
        );
        $this->assertSame(['780.00', '13532.55', '1170.00', '687.45'], [$line->deductions, $line->net_pay, $line->employer_shares, $line->withholding_tax]);
    }

    public function test_the_effective_date_counts_up_to_the_period_end(): void
    {
        $onEnd = $this->createCoveredEmployee(['effective_date' => '2030-09-15']);
        $afterEnd = $this->createCoveredEmployee(['effective_date' => '2030-09-16']);
        $withoutRate = $this->createFullFortnightEmployee();
        $plan = BenefitPlan::factory()->withRate(['effective_from' => '2031-01-01'])->create();
        BenefitEnrollment::factory()->create(['employee_id' => $withoutRate->id, 'benefit_plan_id' => $plan->id]);

        $run = $this->createComputedRun();

        $this->assertCount(2, $this->listBenefitItems($run, $onEnd));
        $this->assertCount(0, $this->listBenefitItems($run, $afterEnd));
        $this->assertCount(0, $this->listBenefitItems($run, $withoutRate));
    }

    public function test_the_end_date_counts_from_the_period_start(): void
    {
        $onStart = $this->createCoveredEmployee(['status' => 'ended', 'end_date' => '2030-09-01']);
        $beforeStart = $this->createCoveredEmployee(['status' => 'ended', 'end_date' => '2030-08-31']);

        $run = $this->createComputedRun();

        $this->assertSame(['780.00', '1170.00'], $this->listBenefitItems($run, $onStart)->pluck('amount')->all());
        $this->assertCount(0, $this->listBenefitItems($run, $beforeStart));
    }

    public function test_an_off_cycle_run_carries_no_premium(): void
    {
        $employee = $this->createCoveredEmployee();
        $runId = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => [$employee->id]])->assertCreated()->json('payroll_run.id');
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '5000.00', 'reason' => 'Off-cycle'])->assertCreated();

        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/compute')->assertOk();

        $this->assertCount(0, $this->listBenefitItems(PayrollRun::findOrFail($runId), $employee));
    }

    public function test_a_new_rate_needs_a_recompute_and_leaves_approved_runs(): void
    {
        $employee = $this->createCoveredEmployee();
        $run = $this->createComputedRun();
        $rate = BenefitPlanRate::factory()->create(['benefit_plan_id' => $this->maxicarePlan->id, 'effective_from' => '2030-09-01', 'member_premium' => '2000.00', 'dependent_premium' => '0.00']);

        $this->approveViaApi($run)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::INPUTS_CHANGED_MESSAGE);
        $this->approveViaApi($this->computeRun($run))->assertOk();
        $rate->forceFill(['member_premium' => '9000.00'])->save();

        $this->assertSame(['500.00', '500.00'], $this->listBenefitItems($run, $employee)->pluck('amount')->all());
    }

    public function test_the_entry_credits_the_premiums_payable_with_both_shares(): void
    {
        $this->createCoveredEmployee();
        $this->setTimings(ContributionTiming::TIMING_FIRST);
        $run = $this->createPostedRun();
        $contributions = fn (string $kind) => (float) PayrollRunItem::where('kind', $kind)->sum('amount');

        $entry = $this->mapEntryByCode($this->findRunEntry($run));

        $this->assertSame(['0.00', '1950.00'], $entry['2140']);
        $this->assertSame([$run->employer_shares, '0.00'], $entry['5020']);
        $this->assertSame(number_format($contributions('employee_share') + $contributions('employer_share'), 2, '.', ''), $entry['2110'][1]);
    }

    public function test_remittance_due_ignores_the_premiums(): void
    {
        $this->createCoveredEmployee();
        $this->setTimings(ContributionTiming::TIMING_FIRST);
        $this->createPostedRun();
        $statutory = (float) PayrollRunItem::whereIn('kind', ['employee_share', 'employer_share', 'tax'])->sum('amount');

        $this->actAsHr()->getJson(self::REMITTANCE_DUE_URL.'?year=2030&month=9')
            ->assertOk()
            ->assertJsonPath('remittance_due.totals.owed', number_format($statutory, 2, '.', ''));
    }

    public function test_the_register_shows_the_employer_cost_before_the_tax(): void
    {
        $this->createCoveredEmployee();
        $this->setTimings(ContributionTiming::TIMING_FIRST);
        $run = $this->createComputedRun();

        $keys = array_column($this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/register')->assertOk()->json('payroll_register.columns'), 'key');

        $position = array_search('employer_cost:BENEFIT_PREMIUM', $keys, true);
        $this->assertStringStartsWith('employer_share:', $keys[$position - 1]);
        $this->assertStringStartsWith('tax:', $keys[$position + 1]);
    }

    public function test_a_missing_premium_type_blocks_the_compute_only_while_enrollments_exist(): void
    {
        $this->createFullFortnightEmployee();
        PayItemType::where('code', PayItemType::CODE_BENEFIT_PREMIUM)->delete();
        $run = $this->createRegularRun($this->createPeriod());
        $computeUrl = self::PAYROLL_RUNS_URL.'/'.$run->id.'/compute';

        $this->actAsHr()->putJson($computeUrl)->assertOk();
        $this->enrollWithDependents(Employee::firstOrFail(), 0);

        $this->actAsHr()->putJson($computeUrl)
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_item_types.0', sprintf(PayrollRunContext::MISSING_TYPE_MESSAGE, 'BENEFIT_PREMIUM'));
    }
}
