<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class PerformanceAccessTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    private const ROUTE_PREFIX = 'api/mis/hr/';

    /** @return Collection<int, LaravelRoute> */
    private function listHrRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.str_replace(self::ROUTE_PREFIX, '', $route->uri()), self::PERFORMANCE_HR_ROUTES, true))
            ->values();
    }

    /** @return Collection<int, LaravelRoute> */
    private function listMeRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::PERFORMANCE_ME_ROUTES, true))
            ->values();
    }

    private function callRoute(LaravelRoute $route, ?string $token): int
    {
        $pendingRequest = $token === null ? $this : $this->withToken($token);

        return $pendingRequest->json($route->methods()[0], '/'.str_replace('{id}', '1', $route->uri()))->getStatusCode();
    }

    private function switchUser(User $user): string
    {
        // the guard keeps the first resolved user for the whole test, so every role starts clean
        $this->app->make('auth')->forgetGuards();

        return $this->createTokenFor($user);
    }

    public function test_the_27_hr_routes_carry_the_hr_roles_and_none_is_admin_only(): void
    {
        $hrRoutes = $this->listHrRoutes();
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        $this->assertCount(27, $hrRoutes);
        $this->assertCount(11, $this->listMeRoutes());

        foreach ($hrRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
            $this->assertNotContains('role:'.Role::ADMIN, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_get_401_on_all_38_routes(): void
    {
        $performanceRoutes = $this->listHrRoutes()->merge($this->listMeRoutes());

        $this->assertCount(38, $performanceRoutes);

        foreach ($performanceRoutes as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_other_staff_roles_get_403_with_the_message_on_the_hr_routes(): void
    {
        foreach (['registrar', 'cashier', 'accountant', 'employee', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($this->listHrRoutes() as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }

        $this->withToken($this->switchUser(User::factory()->registrar()->create(['email' => 'body@school.test'])))
            ->getJson(self::REVIEW_TEMPLATES_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_student_and_parent_get_403_on_all_38_routes(): void
    {
        $performanceRoutes = $this->listHrRoutes()->merge($this->listMeRoutes());

        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());

            foreach ($performanceRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $accountToken), $accountState.' '.$route->uri());
            }
        }
    }

    public function test_hr_and_admin_reach_every_hr_route_without_a_server_error(): void
    {
        foreach ([$this->switchUser(User::factory()->hr()->create(['email' => 'hr@school.test'])), $this->switchUser(User::factory()->admin()->create(['email' => 'admin@school.test']))] as $roleToken) {
            foreach ($this->listHrRoutes() as $route) {
                $statusCode = $this->callRoute($route, $roleToken);
                $this->assertNotContains($statusCode, [401, 403], $route->uri());
                $this->assertLessThan(500, $statusCode, $route->uri());
            }
        }
    }

    public function test_the_11_me_routes_carry_the_employee_roles_and_the_password_gate(): void
    {
        $meRoutes = $this->listMeRoutes();

        $this->assertCount(11, $meRoutes);

        foreach ($meRoutes as $route) {
            $this->assertContains('role:'.implode(',', Role::EMPLOYEE_ROLES), $route->gatherMiddleware(), $route->uri());
            $this->assertContains('password.changed', $route->gatherMiddleware(), $route->uri());
        }
    }
}
