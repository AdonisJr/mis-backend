<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class HrAccessTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private const HR_ROUTE_PREFIX = 'api/mis/hr/';

    private const ADMIN_ONLY_URIS = ['api/mis/hr/audit-logs', 'api/mis/hr/payroll-runs/{id}/approve', 'api/mis/hr/statutory-tables/{id}/activate'];

    private const HR_ROUTE_COUNT = 249;

    private const ROLE_MIDDLEWARE_ALIAS = 'role:';

    /**
     * @return Collection<int, LaravelRoute>
     */
    private function listHrRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())->filter(fn (LaravelRoute $route) => str_starts_with($route->uri(), self::HR_ROUTE_PREFIX))->values();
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

    public function test_guests_get_401_on_every_hr_route(): void
    {
        $hrRoutes = $this->listHrRoutes();

        foreach ($hrRoutes as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }

        $this->assertCount(self::HR_ROUTE_COUNT, $hrRoutes);
    }

    public function test_other_staff_roles_get_403_on_every_hr_route(): void
    {
        $hrRoutes = $this->listHrRoutes();

        foreach (['registrar', 'cashier', 'accountant', 'employee', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($hrRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }
    }

    public function test_student_and_parent_get_403_on_every_hr_route(): void
    {
        $hrRoutes = $this->listHrRoutes();

        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());

            foreach ($hrRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $accountToken), $accountState.' '.$route->uri());
            }
        }
    }

    public function test_hr_reaches_every_hr_route_except_the_admin_only_routes(): void
    {
        $hrToken = $this->createHrToken();
        $reachableRoutes = $this->listHrRoutes()->reject(fn (LaravelRoute $route) => in_array($route->uri(), self::ADMIN_ONLY_URIS, true));

        foreach ($reachableRoutes as $route) {
            $statusCode = $this->callRoute($route, $hrToken);
            $this->assertNotContains($statusCode, [401, 403], $route->uri());
            $this->assertLessThan(500, $statusCode, $route->uri());
        }

        $this->assertCount(self::HR_ROUTE_COUNT - 3, $reachableRoutes);
    }

    public function test_admin_reaches_all_249_hr_routes(): void
    {
        $adminToken = $this->createHrAdminToken();
        $hrRoutes = $this->listHrRoutes();

        foreach ($hrRoutes as $route) {
            $statusCode = $this->callRoute($route, $adminToken);
            $this->assertNotContains($statusCode, [401, 403], $route->uri());
            $this->assertLessThan(500, $statusCode, $route->uri());
        }

        $this->assertCount(self::HR_ROUTE_COUNT, $hrRoutes);
    }

    public function test_hr_gets_403_on_the_admin_audit_list(): void
    {
        $this->withToken($this->createHrToken())->getJson(self::AUDIT_LOGS_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_249_routes_carry_the_hr_roles_and_three_carry_admin_only(): void
    {
        $hrMiddleware = self::ROLE_MIDDLEWARE_ALIAS.implode(',', Role::HR_ROLES);
        $adminMiddleware = self::ROLE_MIDDLEWARE_ALIAS.Role::ADMIN;
        $hrRoutes = $this->listHrRoutes();

        $hrRoleRoutes = $hrRoutes->filter(fn (LaravelRoute $route) => in_array($hrMiddleware, $route->gatherMiddleware(), true));
        $adminRoutes = $hrRoutes->filter(fn (LaravelRoute $route) => in_array($adminMiddleware, $route->gatherMiddleware(), true));

        $this->assertCount(248, $hrRoleRoutes);
        $this->assertCount(3, $adminRoutes);
        $this->assertSame(self::ADMIN_ONLY_URIS, $adminRoutes->map->uri()->sort()->values()->all());
    }

    public function test_hr_logs_in_and_fetches_the_session_user_with_the_hr_role(): void
    {
        User::factory()->hr()->create(['email' => 'hr.login@school.test', 'password' => 'secret-pass-1']);

        $loginToken = $this->postJson('/api/mis/login', ['email' => 'hr.login@school.test', 'password' => 'secret-pass-1'])
            ->assertOk()
            ->assertJsonPath('user.roles', [Role::HR])
            ->json('token');

        $this->withToken($loginToken)->getJson('/api/mis/user')->assertOk()->assertJsonPath('user.roles', [Role::HR]);
    }

    public function test_hr_gets_403_on_the_user_account_list(): void
    {
        $this->withToken($this->createHrToken())->getJson('/api/mis/employees')->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }
}
