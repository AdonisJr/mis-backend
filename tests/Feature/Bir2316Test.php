<?php

namespace Tests\Feature;

use App\Http\Requests\ShowBir2316Request;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithGovernmentReports;
use Tests\TestCase;

class Bir2316Test extends TestCase
{
    use InteractsWithGovernmentReports;
    use RefreshDatabase;

    private const YEAR_REPORT_KEYS = ['year', 'employer', 'employee_count', 'employees', 'totals'];

    private const CERTIFICATE_KEYS = [
        'employee', 'address', 'tin', 'schedule', 'period_from', 'period_to', 'separation_date', 'is_minimum_wage_earner', 'is_annualized', 'present', 'previous', 'annual',
    ];

    private const PRESENT_KEYS = [
        'gross_compensation', 'mwe_basic', 'mwe_premiums', 'thirteenth_month_and_other_benefits', 'de_minimis', 'employee_shares',
        'other_non_taxable', 'total_non_taxable', 'taxable_compensation', 'tax_withheld',
    ];

    /** @var array<string, Employee> */
    private array $employees;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentReports();
        $this->employees = $this->createTaxYearFixture();
    }

    private function fetchYear(string $query = '?year=2091'): TestResponse
    {
        return $this->actAsHr()->getJson(self::BIR_2316_URL.$query);
    }

    /** @return array<string, mixed> */
    private function findRow(TestResponse $response, string $lastName): array
    {
        return collect($response->json('bir_2316.employees'))->firstWhere('employee.last_name', $lastName);
    }

    public function test_a_certificate_carries_present_previous_and_annual_figures(): void
    {
        $response = $this->fetchYear()->assertOk();
        $row = $this->findRow($response, 'Foxtrot');

        $this->assertSame(self::YEAR_REPORT_KEYS, array_keys($response->json('bir_2316')));
        $this->assertSame(self::CERTIFICATE_KEYS, array_keys($row));
        $this->assertSame(self::PRESENT_KEYS, array_keys($row['present']));
        $this->assertSame(['60000.00', '0.00', '0.00', '0.00', '0.00', '2000.00', '0.00', '2000.00', '58000.00', '2400.00'], array_values($row['present']));
        $this->assertSame(['employer_name' => 'Prior School Inc.', 'employer_tin' => '123-456-789-000', 'taxable_compensation' => '150000.00', 'non_taxable_compensation' => '10000.00', 'tax_withheld' => '7500.00'], $row['previous']);
        $this->assertSame(['taxable_compensation' => '208000.00', 'tax_due' => '0.00', 'total_tax_withheld' => '9900.00', 'additional_tax' => '0.00', 'tax_refund' => '9900.00'], $row['annual']);
        $this->assertSame(['with_previous_employer', '2091-01-01', '2091-12-31', null, true, '900-000-001', '9 Fox Road'], [
            $row['schedule'], $row['period_from'], $row['period_to'], $row['separation_date'], $row['is_annualized'], $row['tin'], $row['address'],
        ]);
        $this->assertFalse($row['is_minimum_wage_earner']);
    }

    public function test_an_employee_without_annualization_is_marked_not_annualized(): void
    {
        $response = $this->fetchYear()->assertOk();
        $row = $this->findRow($response, 'Delta');

        $this->assertSame(['minimum_wage', false, null, null, '2091-03-01', '2091-12-31', true], [
            $row['schedule'], $row['is_annualized'], $row['annual'], $row['previous'], $row['period_from'], $row['period_to'], $row['is_minimum_wage_earner'],
        ]);
        $this->assertSame(['24500.00', '24000.00', '500.00', '0.00', '0.00', '0.00', '0.00', '24500.00', '0.00', '0.00'], array_values($row['present']));
        $response->assertJsonPath('bir_2316.employee_count', 3)->assertJsonPath('bir_2316.totals', [
            'not_annualized_count' => 2, 'gross_compensation' => '89500.00', 'taxable_compensation' => '58000.00', 'tax_withheld' => '2400.00',
        ]);
    }

    public function test_a_final_pay_paid_next_year_belongs_to_the_separation_year(): void
    {
        $row = $this->findRow($this->fetchYear()->assertOk(), 'India');

        $this->assertSame(['separated', '2091-11-30', '2091-11-30', '5000.00', '5000.00', '5000.00', '0.00'], [
            $row['schedule'], $row['separation_date'], $row['period_to'], $row['present']['gross_compensation'], $row['present']['thirteenth_month_and_other_benefits'],
            $row['present']['total_non_taxable'], $row['present']['taxable_compensation'],
        ]);

        $nextYear = $this->fetchYear('?year=2092')->assertOk();

        $nextYear->assertJsonPath('bir_2316.employee_count', 0)->assertJsonPath('bir_2316.employees', []);
    }

    public function test_the_employee_filter_limits_the_certificates(): void
    {
        $oneEmployee = $this->fetchYear('?year=2091&employee_ids[]='.$this->employees['F']->id)->assertOk();

        $this->assertSame(['Foxtrot'], array_column(array_column($oneEmployee->json('bir_2316.employees'), 'employee'), 'last_name'));
        $oneEmployee->assertJsonPath('bir_2316.employee_count', 1)->assertJsonPath('bir_2316.totals.not_annualized_count', 0);

        $twoEmployees = $this->fetchYear('?year=2091&employee_ids[]='.$this->employees['D']->id.'&employee_ids[]='.$this->employees['I']->id)->assertOk();

        $this->assertSame(['Delta', 'India'], array_column(array_column($twoEmployees->json('bir_2316.employees'), 'employee'), 'last_name'));
        $twoEmployees->assertJsonPath('bir_2316.totals.gross_compensation', '29500.00');
    }

    public function test_the_2316_request_is_validated(): void
    {
        $tooManyIds = '?year=2091&'.implode('&', array_map(fn (int $id) => 'employee_ids[]='.$id, range(1, ShowBir2316Request::EMPLOYEE_MAX + 1)));
        $invalidCases = [
            'missing year' => ['', 'year'], 'year 1999' => ['?year=1999', 'year'], 'year 2100' => ['?year=2100', 'year'],
            '501 ids' => [$tooManyIds, 'employee_ids'], 'unknown id' => ['?year=2091&employee_ids[]=999999', 'employee_ids.0'],
            'text id' => ['?year=2091&employee_ids[]=abc', 'employee_ids.0'], 'duplicate id' => ['?year=2091&employee_ids[]=1&employee_ids[]=1', 'employee_ids.0'],
            'empty list' => ['?year=2091&employee_ids[]=', 'employee_ids.0'],
        ];

        foreach ($invalidCases as $caseName => [$query, $errorKey]) {
            $this->fetchYear($query)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }
    }
}
