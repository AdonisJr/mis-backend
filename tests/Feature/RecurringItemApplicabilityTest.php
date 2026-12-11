<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use App\Models\PayItemType;
use App\Models\PaySchedule;
use App\Support\PayrollInputFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class RecurringItemApplicabilityTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private const FINDER_ITEM_KEYS = ['recurring_item_id', 'pay_item_type_id', 'kind', 'code', 'amount'];

    private string $hrToken;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
        $this->employee = Employee::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createItem(array $overrides = []): EmployeeRecurringItem
    {
        return EmployeeRecurringItem::factory()->create([
            'employee_id' => $this->employee->id,
            'pay_item_type_id' => PayItemType::findByCode('RICE')->id,
            'start_date' => '2027-01-01',
            ...$overrides,
        ]);
    }

    /** @return list<string> the amounts the finder returns for the period of $schedule starting on $startDate */
    private function findAmounts(PaySchedule $schedule, string $startDate): array
    {
        $finder = new PayrollInputFinder($this->employee, $this->findPeriod($schedule, $startDate));

        return array_column($finder->findRecurringItems(), 'amount');
    }

    public function test_the_item_edges_are_inclusive_on_both_sides(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $startsOnPeriodEnd = $this->createItem(['start_date' => '2027-01-15', 'amount' => '10.00']);
        $startsAfterPeriodEnd = $this->createItem(['start_date' => '2027-01-16', 'amount' => '20.00']);

        $this->assertSame(['10.00'], $this->findAmounts($schedule, '2027-01-01'));
        $this->assertSame(['10.00', '20.00'], $this->findAmounts($schedule, '2027-01-16'));

        $startsOnPeriodEnd->delete();
        $startsAfterPeriodEnd->delete();
        $this->createItem(['end_date' => '2027-01-16', 'amount' => '30.00']);
        $this->createItem(['end_date' => '2027-01-15', 'amount' => '40.00']);

        $this->assertSame(['30.00', '40.00'], $this->findAmounts($schedule, '2027-01-01'));
        $this->assertSame(['30.00'], $this->findAmounts($schedule, '2027-01-16'));
        $this->assertSame([], $this->findAmounts($schedule, '2027-02-01'));
    }

    public function test_an_open_ended_item_applies_to_every_later_period(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $this->createItem(['end_date' => null]);

        $this->assertSame(['1000.00'], $this->findAmounts($schedule, '2027-12-16'));
    }

    public function test_the_cutoff_decides_which_semi_monthly_period_gets_the_item(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $this->createItem(['cutoff' => 'first', 'amount' => '1.00']);
        $this->createItem(['cutoff' => 'second', 'amount' => '2.00']);
        $this->createItem(['cutoff' => 'every', 'amount' => '3.00']);

        $this->assertSame(['1.00', '3.00'], $this->findAmounts($schedule, '2027-03-01'));
        $this->assertSame(['2.00', '3.00'], $this->findAmounts($schedule, '2027-03-16'));
    }

    public function test_first_and_second_cutoffs_never_apply_on_weekly_or_monthly_periods(): void
    {
        $weeklySchedule = PaySchedule::factory()->weekly()->create();
        $monthlySchedule = PaySchedule::factory()->monthly()->create();
        $this->generatePeriods($weeklySchedule, 2027)->assertOk();
        $this->generatePeriods($monthlySchedule, 2027)->assertOk();
        $this->createItem(['cutoff' => 'first']);
        $this->createItem(['cutoff' => 'second']);

        $this->assertSame([], $this->findAmounts($weeklySchedule, '2027-01-02'));
        $this->assertSame([], $this->findAmounts($weeklySchedule, '2027-01-09'));
        $this->assertSame([], $this->findAmounts($monthlySchedule, '2027-01-01'));
    }

    public function test_a_per_month_amount_split_over_a_semi_monthly_month_adds_up_exactly(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $this->createItem(['amount' => '1000.01', 'amount_basis' => 'per_month']);

        $this->assertSame(['500.01'], $this->findAmounts($schedule, '2027-01-01'));
        $this->assertSame(['500.00'], $this->findAmounts($schedule, '2027-01-16'));
    }

    public function test_a_per_month_amount_split_over_five_weekly_periods_adds_up_exactly(): void
    {
        $schedule = PaySchedule::factory()->weekly()->create();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $this->createItem(['amount' => '1000.03', 'amount_basis' => 'per_month']);
        $januaryStarts = ['2026-12-26', '2027-01-02', '2027-01-09', '2027-01-16', '2027-01-23'];

        $januaryAmounts = array_map(fn (string $startDate) => $this->findAmounts($schedule, $startDate)[0], $januaryStarts);

        $this->assertSame(['200.01', '200.01', '200.01', '200.01', '199.99'], $januaryAmounts);
        $this->assertSame('1000.03', (string) array_reduce($januaryAmounts, fn (string $total, string $amount) => bcadd($total, $amount, 2), '0.00'));
    }

    public function test_a_per_month_second_cutoff_item_pays_the_full_amount_and_other_employees_never_appear(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $item = $this->createItem(['cutoff' => 'second', 'amount' => '1000.01', 'amount_basis' => 'per_month']);
        EmployeeRecurringItem::factory()->create(['start_date' => '2027-01-01']);

        $foundItems = (new PayrollInputFinder($this->employee, $this->findPeriod($schedule, '2027-01-16')))->findRecurringItems();

        $this->assertCount(1, $foundItems);
        $this->assertSame(self::FINDER_ITEM_KEYS, array_keys($foundItems[0]));
        $this->assertSame([$item->id, $item->pay_item_type_id, 'earning', 'RICE', '1000.01'], array_values($foundItems[0]));
    }

    public function test_the_finder_returns_items_in_id_order(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $firstItem = $this->createItem(['amount' => '5.00']);
        $secondItem = $this->createItem(['amount' => '1.00', 'pay_item_type_id' => PayItemType::findByCode('CLOTHING')->id]);

        $foundItems = (new PayrollInputFinder($this->employee, $this->findPeriod($schedule, '2027-01-01')))->findRecurringItems();

        $this->assertSame([$firstItem->id, $secondItem->id], array_column($foundItems, 'recurring_item_id'));
        $this->assertSame(['RICE', 'CLOTHING'], array_column($foundItems, 'code'));
    }
}
