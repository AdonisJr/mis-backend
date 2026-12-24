<?php

namespace Tests\Feature;

use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithGovernmentReports;
use Tests\TestCase;

class AlphalistTest extends TestCase
{
    use InteractsWithGovernmentReports;
    use RefreshDatabase;

    private const ALPHALIST_SCHEDULE_KEYS = ['separated', 'minimum_wage', 'with_previous_employer', 'without_previous_employer'];

    private const ALPHALIST_SCHEDULE_LABELS = [
        'Employees separated during the year', 'Minimum wage earners', 'Employees with previous employer(s) within the year', 'Employees with no previous employer within the year',
    ];

    private const TOTAL_KEYS = ['gross_compensation', 'total_non_taxable', 'taxable_compensation', 'tax_withheld'];

    /** @var array<string, Employee> */
    private array $employees;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentReports();
    }

    private function createFullYear(): void
    {
        $this->employees = [...$this->createTaxYearFixture(), ...$this->createAlphalistExtras()];
    }

    private function fetchAlphalist(string $year = '2091'): TestResponse
    {
        return $this->actAsHr()->getJson(self::ALPHALIST_URL.'?year='.$year)->assertOk();
    }

    /** @return array<string, list<string>> the last names of each schedule */
    private function listNamesBySchedule(TestResponse $response): array
    {
        $namesBySchedule = [];

        foreach ($response->json('alphalist.schedules') as $schedule) {
            $namesBySchedule[$schedule['key']] = array_column(array_column($schedule['employees'], 'employee'), 'last_name');
        }

        return $namesBySchedule;
    }

    public function test_employees_land_in_the_schedule_by_the_rule_order(): void
    {
        $this->createFullYear();

        $response = $this->fetchAlphalist();

        $this->assertSame(self::ALPHALIST_SCHEDULE_KEYS, array_column($response->json('alphalist.schedules'), 'key'));
        $this->assertSame(self::ALPHALIST_SCHEDULE_LABELS, array_column($response->json('alphalist.schedules'), 'label'));
        $this->assertSame([
            'separated' => ['Charlie', 'Golf', 'India', 'Juliet'],
            'minimum_wage' => ['Delta'],
            'with_previous_employer' => ['Foxtrot', 'Mike'],
            'without_previous_employer' => ['Echo', 'Hotel', 'Kilo', 'November'],
        ], $this->listNamesBySchedule($response));
        $response->assertJsonPath('alphalist.year', 2091)->assertJsonPath('alphalist.totals.employee_count', 11);
        $this->assertSame([4, 1, 2, 4], array_column($response->json('alphalist.schedules'), 'employee_count'));
    }

    public function test_a_mid_year_hire_lands_by_previous_employer(): void
    {
        $this->createFullYear();

        $rows = collect($this->actAsHr()->getJson(self::BIR_2316_URL.'?year=2091')->assertOk()->json('bir_2316.employees'));

        $mike = $rows->firstWhere('employee.last_name', 'Mike');
        $november = $rows->firstWhere('employee.last_name', 'November');
        $this->assertSame(['with_previous_employer', '2091-06-01', '2091-12-31'], [$mike['schedule'], $mike['period_from'], $mike['period_to']]);
        $this->assertSame(['without_previous_employer', '2091-06-01', '2091-12-31'], [$november['schedule'], $november['period_from'], $november['period_to']]);
    }

    public function test_separation_edges_are_inclusive_within_the_year(): void
    {
        $this->createFullYear();

        $namesBySchedule = $this->listNamesBySchedule($this->fetchAlphalist());

        $this->assertContains('Juliet', $namesBySchedule['separated']);
        $this->assertContains('Golf', $namesBySchedule['separated']);
        $this->assertContains('Hotel', $namesBySchedule['without_previous_employer']);
        $this->assertContains('Kilo', $namesBySchedule['without_previous_employer']);
        $this->assertNotContains('Golf', $namesBySchedule['minimum_wage']);
        $this->assertContains('Echo', $namesBySchedule['without_previous_employer']);
    }

    public function test_schedule_and_overall_totals_add_up(): void
    {
        $this->createFullYear();

        $report = $this->fetchAlphalist()->json('alphalist');
        $schedulesByKey = array_column($report['schedules'], null, 'key');

        $this->assertSame(['gross_compensation' => '24500.00', 'total_non_taxable' => '24500.00', 'taxable_compensation' => '0.00', 'tax_withheld' => '0.00'], $schedulesByKey['minimum_wage']['totals']);
        $this->assertSame(['gross_compensation' => '90000.00', 'total_non_taxable' => '2000.00', 'taxable_compensation' => '88000.00', 'tax_withheld' => '2400.00'], $schedulesByKey['with_previous_employer']['totals']);

        foreach (self::TOTAL_KEYS as $totalKey) {
            $scheduleSum = array_sum(array_map(fn (array $schedule) => (float) $schedule['totals'][$totalKey], $report['schedules']));
            $this->assertEqualsWithDelta($scheduleSum, (float) $report['totals'][$totalKey], 0.001, $totalKey);
        }

        $this->assertSame(array_sum(array_column($report['schedules'], 'employee_count')), $report['totals']['employee_count']);
    }

    public function test_an_empty_year_gives_four_empty_schedules(): void
    {
        $this->createFullYear();

        $report = $this->fetchAlphalist('2095')->json('alphalist');

        $this->assertSame(self::ALPHALIST_SCHEDULE_KEYS, array_column($report['schedules'], 'key'));

        foreach ($report['schedules'] as $schedule) {
            $this->assertSame([0, []], [$schedule['employee_count'], $schedule['employees']]);
            $this->assertSame(['0.00'], array_values(array_unique($schedule['totals'])));
        }

        $this->assertSame(['employee_count' => 0, 'gross_compensation' => '0.00', 'total_non_taxable' => '0.00', 'taxable_compensation' => '0.00', 'tax_withheld' => '0.00'], $report['totals']);
    }
}
