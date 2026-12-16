<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunAccessTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    private const APPROVE_ROUTE = 'PUT api/mis/hr/payroll-runs/{id}/approve';

    private const PAYROLL_RUN_ROUTES = [
        'GET api/mis/hr/payroll-runs', 'POST api/mis/hr/payroll-runs', 'GET api/mis/hr/payroll-runs/{id}', 'PUT api/mis/hr/payroll-runs/{id}/compute',
        self::APPROVE_ROUTE, 'PUT api/mis/hr/payroll-runs/{id}/cancel', 'POST api/mis/hr/payroll-runs/{id}/exclusions',
        'DELETE api/mis/hr/payroll-run-exclusions/{id}', 'POST api/mis/hr/payroll-runs/{id}/adjustments', 'PUT api/mis/hr/payroll-run-adjustments/{id}',
        'DELETE api/mis/hr/payroll-run-adjustments/{id}', 'GET api/mis/hr/payroll-run-lines/{id}', 'GET api/mis/hr/payroll-runs/{id}/register',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return Collection<int, LaravelRoute> */
    private function listRunRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::PAYROLL_RUN_ROUTES, true))
            ->values();
    }

    private function callRoute(LaravelRoute $route, ?string $token): int
    {
        $routeUrl = '/'.str_replace('{id}', '1', $route->uri());
        $pendingRequest = $token === null ? $this : $this->withToken($token);

        return $pendingRequest->json($route->methods()[0], $routeUrl)->getStatusCode();
    }

    private function switchUser(User $user): string
    {
        // the guard keeps the first resolved user for the whole test, so every role starts clean
        $this->app->make('auth')->forgetGuards();

        return $this->createTokenFor($user);
    }

    private function identify(LaravelRoute $route): string
    {
        return $route->methods()[0].' '.$route->uri();
    }

    public function test_the_thirteen_routes_exist_and_carry_the_hr_roles(): void
    {
        $runRoutes = $this->listRunRoutes();
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        $this->assertCount(count(self::PAYROLL_RUN_ROUTES), $runRoutes);
        $this->assertCount(13, $runRoutes);

        foreach ($runRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_only_the_approve_route_is_admin_only(): void
    {
        $adminMiddleware = 'role:'.implode(',', Role::PAYROLL_APPROVER_ROLES);

        $adminRoutes = $this->listRunRoutes()->filter(fn (LaravelRoute $route) => in_array($adminMiddleware, $route->gatherMiddleware(), true));

        $this->assertSame([self::APPROVE_ROUTE], $adminRoutes->map(fn (LaravelRoute $route) => $this->identify($route))->values()->all());
    }

    public function test_guests_get_401_on_every_payroll_run_route(): void
    {
        foreach ($this->listRunRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_the_other_roles_get_403_on_every_payroll_run_route(): void
    {
        $runRoutes = $this->listRunRoutes();

        foreach (['registrar', 'cashier', 'accountant', 'teacher', 'studentAccount', 'parentAccount'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create());

            foreach ($runRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$this->identify($route));
            }
        }

        $this->withToken($roleToken)->getJson(self::PAYROLL_RUNS_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_hr_reaches_twelve_routes_and_gets_403_on_approve(): void
    {
        $hrToken = $this->switchUser(User::factory()->hr()->create(['email' => 'hr.second@school.test']));

        foreach ($this->listRunRoutes() as $route) {
            $statusCode = $this->callRoute($route, $hrToken);

            if ($this->identify($route) === self::APPROVE_ROUTE) {
                $this->assertSame(403, $statusCode);

                continue;
            }

            $this->assertNotContains($statusCode, [401, 403], $this->identify($route));
            $this->assertLessThan(500, $statusCode, $this->identify($route));
        }
    }

    public function test_admin_reaches_all_thirteen_routes(): void
    {
        $adminToken = $this->switchUser(User::factory()->admin()->create(['email' => 'admin.second@school.test']));

        foreach ($this->listRunRoutes() as $route) {
            $statusCode = $this->callRoute($route, $adminToken);

            $this->assertNotContains($statusCode, [401, 403], $this->identify($route));
            $this->assertLessThan(500, $statusCode, $this->identify($route));
        }
    }

    public function test_an_unknown_id_answers_404_on_every_route_that_takes_one(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $missing = self::PAYROLL_RUNS_URL.'/'.self::MISSING_ID;
        $adjustmentBody = ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '10.00', 'reason' => 'Test'];
        $requests = [
            'show' => fn () => $this->actAsAdmin()->getJson($missing),
            'compute' => fn () => $this->actAsAdmin()->putJson($missing.'/compute'),
            'approve' => fn () => $this->actAsAdmin()->putJson($missing.'/approve'),
            'cancel' => fn () => $this->actAsAdmin()->putJson($missing.'/cancel', ['reason' => 'Test']),
            'exclude' => fn () => $this->actAsAdmin()->postJson($missing.'/exclusions', ['employee_id' => $employee->id, 'reason' => 'Test']),
            'adjust' => fn () => $this->actAsAdmin()->postJson($missing.'/adjustments', $adjustmentBody),
            'register' => fn () => $this->actAsAdmin()->getJson($missing.'/register'),
            'include' => fn () => $this->actAsAdmin()->deleteJson(self::PAYROLL_EXCLUSIONS_URL.'/'.self::MISSING_ID),
            'update adjustment' => fn () => $this->actAsAdmin()->putJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.self::MISSING_ID, $adjustmentBody),
            'delete adjustment' => fn () => $this->actAsAdmin()->deleteJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.self::MISSING_ID),
            'line' => fn () => $this->actAsAdmin()->getJson(self::PAYROLL_LINES_URL.'/'.self::MISSING_ID),
        ];

        foreach ($requests as $caseName => $send) {
            $send()->assertNotFound();
        }
    }
}
