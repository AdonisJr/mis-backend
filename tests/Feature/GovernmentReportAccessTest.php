<?php

namespace Tests\Feature;

use App\Models\EmployeeAuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithGovernmentReports;
use Tests\TestCase;

class GovernmentReportAccessTest extends TestCase
{
    use InteractsWithGovernmentReports;
    use RefreshDatabase;

    private const REPORT_URIS = [
        'api/mis/reports/sss-contribution-list', 'api/mis/reports/philhealth-remittance', 'api/mis/reports/pagibig-contributions', 'api/mis/reports/loan-remittance',
        'api/mis/reports/bir-1601c', 'api/mis/reports/bir-2316', 'api/mis/reports/alphalist',
    ];

    private const PROFILE_URI = 'api/mis/employer-profile';

    private const QUERIES = [
        self::SSS_LIST_URL => self::MARCH_QUERY, self::PHILHEALTH_URL => self::MARCH_QUERY, self::PAGIBIG_URL => self::MARCH_QUERY, self::LOAN_URL => self::MARCH_QUERY,
        self::BIR_1601C_URL => self::MARCH_QUERY, self::BIR_2316_URL => '?year=2091', self::ALPHALIST_URL => '?year=2091',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentReports();
    }

    /** @return Collection<int, LaravelRoute> */
    private function listNewRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())->filter(fn (LaravelRoute $route) => in_array($route->uri(), [...self::REPORT_URIS, self::PROFILE_URI], true))->values();
    }

    /** @return Collection<int, LaravelRoute> */
    private function listReportRoutes(): Collection
    {
        return $this->listNewRoutes()->filter(fn (LaravelRoute $route) => $route->uri() !== self::PROFILE_URI)->values();
    }

    private function callRoute(LaravelRoute $route, ?User $user): int
    {
        $pendingRequest = $user === null ? $this : $this->actAsUser($user);
        $routeQuery = self::QUERIES['/'.$route->uri()] ?? '';

        return $pendingRequest->json($route->methods()[0], '/'.$route->uri().$routeQuery)->getStatusCode();
    }

    /** @return list<list<string>> the changed_fields of every government report audit row, in id order */
    private function listAuditFields(): array
    {
        return EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_GOVERNMENT_REPORT)->orderBy('id')->pluck('changed_fields')->all();
    }

    public function test_the_seven_report_routes_carry_the_remittance_roles(): void
    {
        $reportRoutes = $this->listReportRoutes();
        $remittanceMiddleware = 'role:'.implode(',', Role::REMITTANCE_ROLES);

        $this->assertCount(7, $reportRoutes);

        foreach ($reportRoutes as $route) {
            $this->assertSame(['GET', $route->uri()], [$route->methods()[0], $route->uri()]);
            $this->assertContains($remittanceMiddleware, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_the_employer_profile_routes_are_admin_only(): void
    {
        $profileRoutes = $this->listNewRoutes()->filter(fn (LaravelRoute $route) => $route->uri() === self::PROFILE_URI);

        $this->assertSame(['GET', 'PUT'], $profileRoutes->map(fn (LaravelRoute $route) => $route->methods()[0])->sort()->values()->all());

        foreach ($profileRoutes as $route) {
            $this->assertContains('role:'.Role::ADMIN, $route->gatherMiddleware(), $route->methods()[0]);
            $this->assertNotContains('role:'.implode(',', Role::REMITTANCE_ROLES), $route->gatherMiddleware(), $route->methods()[0]);
        }
    }

    public function test_guests_get_401_on_every_new_route(): void
    {
        $this->assertCount(9, $this->listNewRoutes());

        foreach ($this->listNewRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->methods()[0].' '.$route->uri());
        }
    }

    public function test_other_staff_and_mobile_roles_get_403(): void
    {
        foreach (['registrar', 'cashier', 'teacher', 'studentAccount', 'parentAccount'] as $roleState) {
            $roleUser = User::factory()->{$roleState}()->create();

            foreach ($this->listNewRoutes() as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleUser), $roleState.' '.$route->methods()[0].' '.$route->uri());
            }
        }

        $this->actAsUser(User::factory()->registrar()->create())->getJson(self::SSS_LIST_URL.self::MARCH_QUERY)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);

        foreach (['hr', 'accountant'] as $roleState) {
            $this->actAsUser(User::factory()->{$roleState}()->create())->getJson(self::EMPLOYER_PROFILE_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        }
    }

    public function test_hr_and_admin_get_rows_and_one_audit_row_per_listed_employee(): void
    {
        $this->createMarchFixture();

        $this->actAsHr()->getJson(self::SSS_LIST_URL.self::MARCH_QUERY)->assertOk();

        $this->assertSame([['sss_contribution_list:2091-03', 'sss_no'], ['sss_contribution_list:2091-03', 'sss_no']], $this->listAuditFields());
        $this->assertNotNull(EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_GOVERNMENT_REPORT)->value('employee_id'));

        foreach ([self::PHILHEALTH_URL, self::PAGIBIG_URL, self::LOAN_URL, self::BIR_1601C_URL] as $url) {
            $this->actAsAdmin()->getJson($url.self::MARCH_QUERY)->assertOk()->assertJsonCount(1);
        }

        // the March run is a posted 2091 run too, so its two employees join the three of the tax-year fixture
        $this->createTaxYearFixture();
        $this->actAsAdmin()->getJson(self::BIR_2316_URL.'?year=2091')->assertOk()->assertJsonCount(5, 'bir_2316.employees');
        $this->actAsAdmin()->getJson(self::ALPHALIST_URL.'?year=2091')->assertOk()->assertJsonPath('alphalist.totals.employee_count', 5);

        $this->assertSame([
            ...array_fill(0, 2, ['sss_contribution_list:2091-03', 'sss_no']), ...array_fill(0, 2, ['philhealth_remittance:2091-03', 'philhealth_no']),
            ...array_fill(0, 2, ['pagibig_contributions:2091-03', 'pagibig_mid']), ...array_fill(0, 2, ['loan_remittance:2091-03', 'sss_no', 'pagibig_mid']),
            ...array_fill(0, 5, ['bir_2316:2091', 'tin']), ...array_fill(0, 5, ['alphalist:2091', 'tin']),
        ], $this->listAuditFields());
        $this->assertStringNotContainsString('90-0000001-0', json_encode(EmployeeAuditLog::all()->toArray()));
        $this->assertStringNotContainsString('900-000-001', json_encode(EmployeeAuditLog::all()->toArray()));
    }

    public function test_the_accountant_gets_totals_and_tie_out_without_rows_or_audit(): void
    {
        $this->createMarchFixture();
        $accountant = User::factory()->accountant()->create();

        foreach ($this->listMonthlyUrls() as $url) {
            $report = current($this->actAsUser($accountant)->getJson($url.self::MARCH_QUERY)->assertOk()->json());

            $this->assertSame([2, 3], [$report['employee_count'], count($report['tie_out'])], $url);
            $this->assertNull($report['employees'] ?? null, $url);
        }

        $sssReport = $this->actAsUser($accountant)->getJson(self::SSS_LIST_URL.self::MARCH_QUERY)->assertOk()->assertJsonPath('sss_contribution_list.totals.total', '5740.00');
        $this->assertNull($sssReport->json('sss_contribution_list.employees'));

        $employees = $this->createTaxYearFixture();
        $certificates = $this->actAsUser($accountant)->getJson(self::BIR_2316_URL.'?year=2091&employee_ids[]='.$employees['F']->id)->assertOk();
        $this->assertNull($certificates->json('bir_2316.employees'));
        $certificates->assertJsonPath('bir_2316.employee_count', 1)->assertJsonPath('bir_2316.totals.gross_compensation', '60000.00');

        $alphalist = $this->actAsUser($accountant)->getJson(self::ALPHALIST_URL.'?year=2091')->assertOk();
        $this->assertSame([null, null, null, null], array_column($alphalist->json('alphalist.schedules'), 'employees'));
        $alphalist->assertJsonPath('alphalist.totals.employee_count', 5);
        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_GOVERNMENT_REPORT)->count());
    }

    public function test_a_failed_audit_write_keeps_no_partial_rows(): void
    {
        $this->createMarchFixture();
        $writeCount = 0;
        EmployeeAuditLog::creating(function () use (&$writeCount) {
            if (++$writeCount === 2) {
                throw new RuntimeException('audit store unavailable');
            }
        });

        $this->actAsHr()->getJson(self::SSS_LIST_URL.self::MARCH_QUERY)->assertStatus(500);

        $this->assertSame(2, $writeCount);
        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_GOVERNMENT_REPORT)->count());
    }
}
