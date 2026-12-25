<?php

namespace Tests\Feature;

use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitReportTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function createNamedEmployee(string $lastName, array $fields = []): Employee
    {
        return Employee::factory()->create(['last_name' => $lastName, ...$fields]);
    }

    public function test_the_enrollment_report_lists_who_is_in_force_on_the_date(): void
    {
        $this->enrollWithDependents($this->createNamedEmployee('Bautista'), 2);
        $this->enrollWithDependents($this->createNamedEmployee('Abad'), 0)->forceFill(['status' => 'ended', 'end_date' => '2030-09-10'])->save();
        $url = self::ENROLLMENT_REPORT_URL.'?benefit_plan_id='.$this->maxicarePlan->id;

        $report = $this->actAsHr()->getJson($url.'&as_of=2030-09-10')->assertOk()->json('benefit_enrollment_report');

        $this->assertSame(self::ENROLLMENT_REPORT_KEYS, array_keys($report));
        $this->assertSame(self::ENROLLMENT_REPORT_ROW_KEYS, array_keys($report['rows'][0]));
        $this->assertSame(['Abad', 'Bautista'], array_column(array_column($report['rows'], 'employee'), 'last_name'));
        $this->assertSame(['id', 'last_name', 'first_name', 'middle_name', 'relationship', 'birth_date'], array_keys($report['rows'][1]['covered_dependents'][0]));
        $this->assertSame(['enrollee_count' => 2, 'dependent_count' => 2, 'monthly_premium' => '5400.00', 'employee_share' => '2160.00', 'employer_share' => '3240.00'], $report['totals']);
        $this->actAsHr()->getJson($url.'&as_of=2030-09-11')->assertJsonCount(1, 'benefit_enrollment_report.rows');
        $this->actAsHr()->getJson($url.'&as_of=2030-01-01')->assertJsonCount(2, 'benefit_enrollment_report.rows');
        $this->actAsHr()->getJson($url.'&as_of=2029-12-31')->assertJsonCount(0, 'benefit_enrollment_report.rows');
        $this->actAsHr()->getJson($url.'&as_of=2019-12-31')->assertJsonPath('benefit_enrollment_report.rate', null)->assertJsonPath('benefit_enrollment_report.totals.monthly_premium', '0.00');
    }

    public function test_the_report_needs_a_known_plan(): void
    {
        foreach ([self::ENROLLMENT_REPORT_URL, self::ENROLLMENT_REPORT_URL.'?benefit_plan_id=999', self::COVERAGE_GAPS_URL, self::COVERAGE_GAPS_URL.'?benefit_plan_id=999'] as $url) {
            $this->actAsHr()->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('benefit_plan_id');
        }
    }

    public function test_the_premium_summary_counts_posted_runs_with_the_deferred_shortfall(): void
    {
        $paidInFull = $this->createFullFortnightEmployee();
        $this->enrollWithDependents($paidInFull, 2);
        $shortPaid = $this->createPaidEmployee('daily', '500.00');
        $this->logFullDays($shortPaid, ['2030-09-02']);
        $expensive = BenefitPlan::factory()->withRate(['member_premium' => '5000.00', 'employer_share_percent' => '0.00', 'employee_share_percent' => '100.00'])->create(['provider' => 'Zeta', 'name' => 'Full']);
        BenefitEnrollment::factory()->create(['employee_id' => $shortPaid->id, 'benefit_plan_id' => $expensive->id]);
        $run = $this->createComputedRun();
        $url = self::PREMIUM_SUMMARY_URL.'?year=2030&month=9';

        $this->actAsHr()->getJson($url)->assertOk()->assertJsonPath('benefit_premium_summary.run_count', 0)->assertJsonPath('benefit_premium_summary.rows', []);
        $this->approveViaApi($run)->assertOk();
        $summary = $this->actAsHr()->getJson($url)->assertOk()->json('benefit_premium_summary');

        $this->assertSame(self::PREMIUM_SUMMARY_KEYS, array_keys($summary));
        $this->assertSame(self::PREMIUM_SUMMARY_ROW_KEYS, array_keys($summary['rows'][0]));
        $this->assertSame(['2030-09', 1], [$summary['month'], $summary['run_count']]);
        $this->assertSame(['Maxicare', 'Zeta'], array_column(array_column($summary['rows'], 'benefit_plan'), 'provider'));
        $this->assertGreaterThan(0, (float) $this->findLine($run->refresh(), $shortPaid)->deferred);
        $this->assertSame(['780.00', '2500.00'], array_column($summary['rows'], 'employee_share'));
        $this->assertSame(['enrollee_count' => 2, 'employee_share' => '3280.00', 'employer_share' => '1170.00', 'total_premium' => '4450.00'], $summary['totals']);
    }

    public function test_the_year_and_month_are_validated(): void
    {
        $this->actAsHr()->getJson(self::PREMIUM_SUMMARY_URL)->assertUnprocessable()->assertJsonValidationErrors(['year', 'month']);
        $this->actAsHr()->getJson(self::PREMIUM_SUMMARY_URL.'?year=1999&month=13')->assertUnprocessable()->assertJsonValidationErrors(['year', 'month']);
    }

    public function test_coverage_gaps_list_the_eligible_uncovered_employees(): void
    {
        $plan = $this->createMaxicareGold(['min_service_months' => 6]);
        $uncovered = $this->createNamedEmployee('Abad');
        BenefitEnrollment::factory()->create(['employee_id' => $this->createNamedEmployee('Covered')->id, 'benefit_plan_id' => $plan->id]);
        $this->createNamedEmployee('Contractual', ['employment_type' => 'contractual']);
        $this->createNamedEmployee('Newhire', ['hire_date' => '2030-09-01']);
        Employee::factory()->separated()->create();
        $lapsed = $this->createNamedEmployee('Zamora');
        BenefitEnrollment::factory()->ended('2030-09-19')->create(['employee_id' => $lapsed->id, 'benefit_plan_id' => $plan->id]);

        $gaps = $this->actAsHr()->getJson(self::COVERAGE_GAPS_URL.'?benefit_plan_id='.$plan->id)->assertOk()->json('benefit_coverage_gaps');

        $this->assertSame([$uncovered->id, $lapsed->id], array_column(array_column($gaps['rows'], 'employee'), 'id'));
        $this->assertSame(['employee_count' => 2], $gaps['totals']);
    }

    public function test_the_gap_report_has_the_documented_keys(): void
    {
        $plan = $this->createMaxicareGold();
        $this->createNamedEmployee('Abad');

        $gaps = $this->actAsHr()->getJson(self::COVERAGE_GAPS_URL.'?benefit_plan_id='.$plan->id)->assertOk()->json('benefit_coverage_gaps');

        $this->assertSame(self::COVERAGE_GAP_KEYS, array_keys($gaps));
        $this->assertSame(['id', 'type', 'provider', 'name', 'eligible_employment_types', 'min_service_months'], array_keys($gaps['benefit_plan']));
        $this->assertSame(self::COVERAGE_GAP_ROW_KEYS, array_keys($gaps['rows'][0]));
        $this->assertSame(['2030-09-20', '2020-01-15'], [$gaps['as_of'], $gaps['rows'][0]['hire_date']]);
    }
}
