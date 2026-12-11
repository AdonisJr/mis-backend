<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class PayrollSetupAccessTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private const PAYROLL_ROUTES = [
        'GET api/mis/hr/pay-schedules', 'POST api/mis/hr/pay-schedules', 'GET api/mis/hr/pay-schedules/{id}', 'PUT api/mis/hr/pay-schedules/{id}',
        'PUT api/mis/hr/pay-schedules/{id}/deactivate', 'PUT api/mis/hr/pay-schedules/{id}/reactivate', 'DELETE api/mis/hr/pay-schedules/{id}',
        'GET api/mis/hr/pay-schedules/{id}/periods', 'POST api/mis/hr/pay-schedules/{id}/periods', 'DELETE api/mis/hr/pay-periods/{id}',
        'GET api/mis/hr/employees/{id}/pay-schedules', 'POST api/mis/hr/employees/{id}/pay-schedules',
        'GET api/mis/hr/pay-item-types', 'POST api/mis/hr/pay-item-types', 'GET api/mis/hr/pay-item-types/{id}', 'PUT api/mis/hr/pay-item-types/{id}',
        'DELETE api/mis/hr/pay-item-types/{id}', 'GET api/mis/hr/account-options',
        'GET api/mis/hr/employees/{id}/recurring-items', 'POST api/mis/hr/employees/{id}/recurring-items', 'PUT api/mis/hr/recurring-items/{id}',
        'DELETE api/mis/hr/recurring-items/{id}',
        'GET api/mis/hr/employees/{id}/loans', 'POST api/mis/hr/employees/{id}/loans', 'GET api/mis/hr/loans/{id}', 'PUT api/mis/hr/loans/{id}',
        'PUT api/mis/hr/loans/{id}/cancel', 'POST api/mis/hr/loans/{id}/adjustments',
    ];

    /**
     * @return Collection<int, LaravelRoute>
     */
    private function listPayrollRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::PAYROLL_ROUTES, true))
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

    public function test_the_payroll_setup_routes_exist_and_carry_the_hr_roles(): void
    {
        $payrollRoutes = $this->listPayrollRoutes();
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        $this->assertCount(count(self::PAYROLL_ROUTES), $payrollRoutes);
        $this->assertCount(28, $payrollRoutes);

        foreach ($payrollRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_get_401_on_every_payroll_setup_route(): void
    {
        foreach ($this->listPayrollRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_other_staff_roles_get_403_with_the_unauthorized_body(): void
    {
        $payrollRoutes = $this->listPayrollRoutes();

        foreach (['registrar', 'cashier', 'accountant', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($payrollRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }

        $this->withToken($roleToken)->getJson(self::PAY_SCHEDULES_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_student_and_parent_get_403_on_every_payroll_setup_route(): void
    {
        $payrollRoutes = $this->listPayrollRoutes();

        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());

            foreach ($payrollRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $accountToken), $accountState.' '.$route->uri());
            }
        }
    }

    public function test_hr_and_admin_reach_every_payroll_setup_route(): void
    {
        $payrollRoutes = $this->listPayrollRoutes();
        $hrToken = $this->switchUser(User::factory()->hr()->create(['email' => 'hr@school.test']));

        foreach ($payrollRoutes as $route) {
            $statusCode = $this->callRoute($route, $hrToken);
            $this->assertNotContains($statusCode, [401, 403], 'hr '.$route->uri());
            $this->assertLessThan(500, $statusCode, 'hr '.$route->uri());
        }

        $adminToken = $this->switchUser(User::factory()->admin()->create(['email' => 'acting@admin.test']));

        foreach ($payrollRoutes as $route) {
            $statusCode = $this->callRoute($route, $adminToken);
            $this->assertNotContains($statusCode, [401, 403], 'admin '.$route->uri());
            $this->assertLessThan(500, $statusCode, 'admin '.$route->uri());
        }
    }
}
