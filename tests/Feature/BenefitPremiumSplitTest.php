<?php

namespace Tests\Feature;

use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\BenefitPlanRate;
use App\Models\Employee;
use App\Support\BenefitPremiumCalculator;
use App\Support\PayrollInputFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitPremiumSplitTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    private const ROUNDING_RATE = ['member_premium' => '1000.00', 'dependent_premium' => '333.33', 'employer_share_percent' => '33.33', 'employee_share_percent' => '66.67'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_the_member_and_two_dependents_split_60_40(): void
    {
        $rate = $this->createMaxicareGold()->rates()->firstOrFail();

        $this->assertSame(['monthly_premium' => '3900.00', 'employee_share' => '1560.00', 'employer_share' => '2340.00'], (new BenefitPremiumCalculator($rate))->calculate(2));
    }

    public function test_the_centavo_goes_to_the_employee_side(): void
    {
        $shares = (new BenefitPremiumCalculator(new BenefitPlanRate(self::ROUNDING_RATE)))->calculate(1);

        $this->assertSame(['monthly_premium' => '1333.33', 'employee_share' => '888.93', 'employer_share' => '444.40'], $shares);
    }

    public function test_an_employer_paid_plan_makes_no_deduction(): void
    {
        $employee = $this->createFullFortnightEmployee();
        $plan = BenefitPlan::factory()->withRate(['employer_share_percent' => '100.00', 'employee_share_percent' => '0.00'])->create();
        $this->enrollIn($employee, $plan);

        $line = $this->findLine($this->createComputedRun(), $employee);

        $this->assertSame(['employer_cost'], $line->items->where('source', 'benefit')->pluck('kind')->values()->all());
        $this->assertSame('500.00', $line->items->firstWhere('source', 'benefit')->amount);
        $this->assertSame('0.00', $line->deductions);
    }

    public function test_the_last_period_of_the_month_takes_the_remainder(): void
    {
        $employee = Employee::factory()->create();
        $plan = BenefitPlan::factory()->withRate(self::ROUNDING_RATE)->create();
        $this->enrollIn($employee, $plan)->dependents()->attach($employee->dependents()->create(['last_name' => 'Reyes', 'first_name' => 'Ana', 'relationship' => 'child', 'birth_date' => '2016-01-01', 'sex' => 'female']));

        $first = (new PayrollInputFinder($employee, $this->createPeriod()))->findBenefitPremiums();
        $second = (new PayrollInputFinder($employee, $this->createSecondPeriod()))->findBenefitPremiums();

        $this->assertSame(['444.47', '222.20'], [$first[0]['employee_amount'], $first[0]['employer_amount']]);
        $this->assertSame(['444.46', '222.20'], [$second[0]['employee_amount'], $second[0]['employer_amount']]);
    }

    public function test_the_enrollment_shares_equal_the_calculator(): void
    {
        $enrollment = $this->enrollWithDependents(Employee::factory()->create(), 1);
        $shares = (new BenefitPremiumCalculator($this->maxicarePlan->rates()->firstOrFail()))->calculate(1);

        $response = $this->actAsHr()->getJson(self::HR_EMPLOYEES_URL.'/'.$enrollment->employee_id.'/benefit-enrollments')->assertOk();

        foreach ($shares as $key => $amount) {
            $response->assertJsonPath('benefit_enrollments.0.'.$key, $amount);
        }
    }

    public function test_the_rate_in_force_on_the_period_end_is_used(): void
    {
        $employee = Employee::factory()->create();
        $this->enrollWithDependents($employee, 0);
        BenefitPlanRate::factory()->create(['benefit_plan_id' => $this->maxicarePlan->id, 'effective_from' => '2030-09-15', 'member_premium' => '2000.00']);
        BenefitPlanRate::factory()->create(['benefit_plan_id' => $this->maxicarePlan->id, 'effective_from' => '2030-09-16', 'member_premium' => '9000.00']);

        $premiums = (new PayrollInputFinder($employee, $this->createPeriod()))->findBenefitPremiums();

        // 2000.00 at the factory's 50/50, half of the month
        $this->assertSame(['500.00', '500.00'], [$premiums[0]['employee_amount'], $premiums[0]['employer_amount']]);
    }

    private function enrollIn(Employee $employee, BenefitPlan $plan): BenefitEnrollment
    {
        return BenefitEnrollment::factory()->create(['employee_id' => $employee->id, 'benefit_plan_id' => $plan->id]);
    }
}
