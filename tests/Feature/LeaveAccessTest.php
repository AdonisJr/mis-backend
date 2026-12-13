<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveAccessTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private const LEAVE_ROUTES = [
        'GET api/mis/hr/leave-types', 'POST api/mis/hr/leave-types', 'GET api/mis/hr/leave-types/{id}', 'PUT api/mis/hr/leave-types/{id}',
        'PUT api/mis/hr/leave-types/{id}/deactivate', 'PUT api/mis/hr/leave-types/{id}/reactivate', 'DELETE api/mis/hr/leave-types/{id}',
        'GET api/mis/hr/leave-balances', 'GET api/mis/hr/employees/{id}/leave-balances', 'GET api/mis/hr/leave-balances/{id}',
        'POST api/mis/hr/leave-balances/adjustments', 'POST api/mis/hr/leave-balances/carry-over',
        'GET api/mis/hr/leave-requests', 'GET api/mis/hr/leave-requests/day-count', 'POST api/mis/hr/leave-requests', 'GET api/mis/hr/leave-requests/{id}',
        'PUT api/mis/hr/leave-requests/{id}/approve', 'PUT api/mis/hr/leave-requests/{id}/reject', 'PUT api/mis/hr/leave-requests/{id}/cancel',
        'GET api/mis/hr/leave-calendar',
    ];

    /**
     * @return Collection<int, LaravelRoute>
     */
    private function listLeaveRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::LEAVE_ROUTES, true))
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

    public function test_the_twenty_leave_routes_exist_and_carry_the_hr_roles(): void
    {
        $leaveRoutes = $this->listLeaveRoutes();
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        $this->assertCount(20, $leaveRoutes);

        foreach ($leaveRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_get_401_on_every_leave_route(): void
    {
        foreach ($this->listLeaveRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_other_staff_roles_get_403_with_the_unauthorized_body(): void
    {
        $leaveRoutes = $this->listLeaveRoutes();

        foreach (['registrar', 'cashier', 'accountant', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($leaveRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }

        $this->withToken($roleToken)->getJson(self::LEAVE_TYPES_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_student_and_parent_get_403_on_every_leave_route(): void
    {
        $leaveRoutes = $this->listLeaveRoutes();

        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());

            foreach ($leaveRoutes as $route) {
                $this->assertSame(403, $this->callRoute($route, $accountToken), $accountState.' '.$route->uri());
            }
        }
    }

    public function test_hr_and_admin_reach_every_leave_route_without_a_server_error(): void
    {
        $leaveRoutes = $this->listLeaveRoutes();

        foreach (['hr' => User::factory()->hr()->create(['email' => 'hr@school.test']), 'admin' => User::factory()->admin()->create(['email' => 'acting@admin.test'])] as $label => $user) {
            $userToken = $this->switchUser($user);

            foreach ($leaveRoutes as $route) {
                $statusCode = $this->callRoute($route, $userToken);
                $this->assertNotContains($statusCode, [401, 403], $label.' '.$route->uri());
                $this->assertLessThan(500, $statusCode, $label.' '.$route->uri());
            }
        }
    }
}
