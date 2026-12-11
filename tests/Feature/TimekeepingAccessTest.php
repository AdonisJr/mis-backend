<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class TimekeepingAccessTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private const TIMEKEEPING_ROUTES = [
        'PUT api/mis/hr/employees/{id}/rfid', 'DELETE api/mis/hr/employees/{id}/rfid',
        'GET api/mis/hr/work-schedules', 'POST api/mis/hr/work-schedules', 'GET api/mis/hr/work-schedules/{id}', 'PUT api/mis/hr/work-schedules/{id}',
        'DELETE api/mis/hr/work-schedules/{id}', 'PUT api/mis/hr/work-schedules/{id}/deactivate', 'PUT api/mis/hr/work-schedules/{id}/reactivate',
        'GET api/mis/hr/employees/{id}/work-schedules', 'POST api/mis/hr/employees/{id}/work-schedules',
        'GET api/mis/hr/holidays', 'POST api/mis/hr/holidays', 'PUT api/mis/hr/holidays/{id}', 'DELETE api/mis/hr/holidays/{id}',
        'GET api/mis/hr/daily-records', 'GET api/mis/hr/pay-periods/{id}/timekeeping-summary',
        'GET api/mis/hr/time-corrections', 'POST api/mis/hr/time-corrections', 'GET api/mis/hr/time-corrections/{id}',
        'PUT api/mis/hr/time-corrections/{id}/approve', 'PUT api/mis/hr/time-corrections/{id}/reject',
        'GET api/mis/hr/overtime-requests', 'POST api/mis/hr/overtime-requests', 'GET api/mis/hr/overtime-requests/{id}',
        'PUT api/mis/hr/overtime-requests/{id}/approve', 'PUT api/mis/hr/overtime-requests/{id}/reject',
    ];

    /**
     * @return Collection<int, LaravelRoute>
     */
    private function listTimekeepingRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::TIMEKEEPING_ROUTES, true))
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

    public function test_the_timekeeping_routes_exist_and_carry_the_hr_roles(): void
    {
        $timekeepingRoutes = $this->listTimekeepingRoutes();
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        $this->assertCount(27, $timekeepingRoutes);

        foreach ($timekeepingRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_get_401_on_every_timekeeping_route(): void
    {
        foreach ($this->listTimekeepingRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_other_staff_roles_get_403_with_the_unauthorized_body(): void
    {
        $timekeepingRoutes = $this->listTimekeepingRoutes();

        foreach (['registrar', 'cashier', 'accountant', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($timekeepingRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }

        $this->withToken($roleToken)->getJson(self::HOLIDAYS_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_student_and_parent_get_403_on_every_timekeeping_route(): void
    {
        $timekeepingRoutes = $this->listTimekeepingRoutes();

        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());

            foreach ($timekeepingRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $accountToken), $accountState.' '.$route->uri());
            }
        }
    }

    public function test_hr_and_admin_reach_every_timekeeping_route(): void
    {
        $timekeepingRoutes = $this->listTimekeepingRoutes();

        foreach (['hr' => User::factory()->hr()->create(['email' => 'hr@school.test']), 'admin' => User::factory()->admin()->create(['email' => 'acting@admin.test'])] as $label => $user) {
            $userToken = $this->switchUser($user);

            foreach ($timekeepingRoutes as $route) {
                $statusCode = $this->callRoute($route, $userToken);
                $this->assertNotContains($statusCode, [401, 403], $label.' '.$route->uri());
                $this->assertLessThan(500, $statusCode, $label.' '.$route->uri());
            }
        }
    }
}
