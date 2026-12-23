<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithYearEndPayroll;
use Tests\TestCase;

class YearEndPayrollAccessTest extends TestCase
{
    use InteractsWithYearEndPayroll;
    use RefreshDatabase;

    private const YEAR_END_ROUTES = [
        'GET api/mis/hr/thirteenth-month', 'POST api/mis/hr/thirteenth-month-runs', 'GET api/mis/hr/annualization', 'POST api/mis/hr/annualization-runs',
        'GET api/mis/hr/tax-annualizations', 'GET api/mis/hr/employees/{id}/previous-employer-incomes', 'POST api/mis/hr/employees/{id}/previous-employer-incomes',
        'PUT api/mis/hr/previous-employer-incomes/{id}', 'DELETE api/mis/hr/previous-employer-incomes/{id}', 'GET api/mis/hr/employees/{id}/final-pay',
        'POST api/mis/hr/employees/{id}/final-pay', 'GET api/mis/hr/employees/{id}/certificate-of-employment', 'GET api/mis/hr/tax-exemption-ceilings',
        'POST api/mis/hr/tax-exemption-ceilings',
    ];

    /** @return Collection<int, LaravelRoute> */
    private function listYearEndRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::YEAR_END_ROUTES, true))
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
        $this->app->make('auth')->forgetGuards();

        return $this->createTokenFor($user);
    }

    public function test_the_fourteen_routes_carry_the_hr_roles_and_none_is_admin_only(): void
    {
        $yearEndRoutes = $this->listYearEndRoutes();
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        $this->assertCount(14, $yearEndRoutes);

        foreach ($yearEndRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
            $this->assertNotContains('role:'.Role::ADMIN, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_get_401_on_every_year_end_route(): void
    {
        foreach ($this->listYearEndRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_other_staff_roles_get_403_with_the_unauthorized_body(): void
    {
        $yearEndRoutes = $this->listYearEndRoutes();

        foreach (['registrar', 'cashier', 'accountant', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($yearEndRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }

        $this->withToken($roleToken)->getJson(self::CEILINGS_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_student_and_parent_get_403_on_every_year_end_route(): void
    {
        $yearEndRoutes = $this->listYearEndRoutes();

        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());

            foreach ($yearEndRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $accountToken), $accountState.' '.$route->uri());
            }
        }
    }

    public function test_hr_and_admin_reach_every_year_end_route_without_a_server_error(): void
    {
        $yearEndRoutes = $this->listYearEndRoutes();

        foreach (['hr' => User::factory()->hr()->create(['email' => 'hr@school.test']), 'admin' => User::factory()->admin()->create(['email' => 'acting@admin.test'])] as $label => $user) {
            $userToken = $this->switchUser($user);

            foreach ($yearEndRoutes as $route) {
                $statusCode = $this->callRoute($route, $userToken);
                $this->assertNotContains($statusCode, [401, 403], $label.' '.$route->uri());
                $this->assertLessThan(500, $statusCode, $label.' '.$route->uri());
            }
        }
    }
}
