<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class SelfServiceAccessTest extends TestCase
{
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const PUBLIC_URIS = ['api/mis/login', 'api/mis/mobile/login'];

    // the session group: the same routes every staff role reaches without the password gate
    private const SESSION_ROUTES = [
        'GET api/mis/user', 'POST api/mis/logout', 'PUT api/mis/password', 'GET api/mis/school-years/get-active', 'GET api/mis/school-years',
        'GET api/mis/school-years/{id}/terms', 'GET api/mis/terms/get-active', 'GET api/mis/grade-levels',
    ];

    private const ME_ROUTE_COUNT = 42;

    private const SWEEP_ROUTE_COUNT = 483;

    private const NOTIFICATION_ID = '00000000-0000-4000-8000-000000000001';

    // the 9 routes that answer without a linked record: the notification inbox and the six decision routes
    private const RECORD_FREE_URI_MARKERS = ['/notifications', '/approve', '/reject'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return Collection<int, RoutingRoute> */
    private function listMeRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/mis/me/'))->values();
    }

    private function buildUrl(RoutingRoute $route): string
    {
        return '/'.str_replace('{notificationId}', self::NOTIFICATION_ID, str_replace('{id}', '1', $route->uri()));
    }

    private function isRoleListWithEmployee(mixed $middleware): bool
    {
        return is_string($middleware) && str_starts_with($middleware, 'role:') && in_array(Role::EMPLOYEE, explode(',', substr($middleware, 5)), true);
    }

    public function test_login_and_user_carry_the_employee_role(): void
    {
        $employeeUser = $this->createSelfServiceUser();
        $employeeUser->forceFill(['password' => 'secret-pass-1'])->save();

        $loginResponse = $this->postJson('/api/mis/login', ['email' => $employeeUser->email, 'password' => 'secret-pass-1'])->assertOk()->assertJsonPath('user.roles', [Role::EMPLOYEE]);

        $this->withToken($loginResponse->json('token'))->getJson('/api/mis/user')->assertOk()->assertJsonPath('user.roles', [Role::EMPLOYEE]);
    }

    public function test_employee_gets_403_on_every_route_outside_the_session_and_me_routes(): void
    {
        $employeeToken = $this->createSelfToken($this->createSelfServiceUser());
        $checkedRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/mis/'))
            ->reject(fn (RoutingRoute $route) => in_array($route->uri(), self::PUBLIC_URIS, true))
            ->reject(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/mis/me/') || in_array($route->methods()[0].' '.$route->uri(), self::SESSION_ROUTES, true));

        foreach ($checkedRoutes as $route) {
            $this->withToken($employeeToken)->json($route->methods()[0], str_replace(['{quarter}', '{activityId}', '{parentId}', '{typeId}'], '1', $this->buildUrl($route)))
                ->assertForbidden()
                ->assertExactJson(self::FORBIDDEN_BODY);
        }

        $this->assertCount(self::SWEEP_ROUTE_COUNT, $checkedRoutes);
    }

    public function test_employee_reachable_routes_are_the_session_and_me_routes(): void
    {
        $reachableRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/mis/'))
            ->filter(fn (RoutingRoute $route) => collect($route->gatherMiddleware())->contains(fn ($middleware) => $this->isRoleListWithEmployee($middleware)));

        $this->assertCount(count(self::SESSION_ROUTES) + self::ME_ROUTE_COUNT, $reachableRoutes);

        foreach ($reachableRoutes as $route) {
            $isKnown = str_starts_with($route->uri(), 'api/mis/me/') || in_array($route->methods()[0].' '.$route->uri(), self::SESSION_ROUTES, true);
            $this->assertTrue($isKnown, $route->uri());
        }
    }

    public function test_guest_gets_401_on_every_me_route(): void
    {
        $meRoutes = $this->listMeRoutes();

        foreach ($meRoutes as $route) {
            $this->json($route->methods()[0], $this->buildUrl($route))->assertUnauthorized();
        }

        $this->assertCount(self::ME_ROUTE_COUNT, $meRoutes);
    }

    public function test_student_and_parent_get_403_on_every_me_route(): void
    {
        foreach ([User::factory()->studentAccount()->create(), User::factory()->parentAccount()->create()] as $mobileUser) {
            $mobileToken = $this->createTokenFor($mobileUser);

            foreach ($this->listMeRoutes() as $route) {
                $this->app['auth']->forgetGuards();
                $this->withToken($mobileToken)->json($route->methods()[0], $this->buildUrl($route))->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
            }
        }
    }

    public function test_every_staff_route_except_the_session_group_carries_the_password_gate(): void
    {
        $staffRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/mis/') && ! str_starts_with($route->uri(), 'api/mis/mobile/'))
            ->reject(fn (RoutingRoute $route) => in_array($route->uri(), self::PUBLIC_URIS, true) || in_array($route->methods()[0].' '.$route->uri(), self::SESSION_ROUTES, true));

        foreach ($staffRoutes as $route) {
            $this->assertContains('password.changed', $route->gatherMiddleware(), $route->methods()[0].' '.$route->uri());
        }

        $sessionRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::SESSION_ROUTES, true));
        $this->assertCount(count(self::SESSION_ROUTES), $sessionRoutes);

        foreach ($sessionRoutes as $route) {
            $this->assertNotContains('password.changed', $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_login_without_hr_record_gets_403_on_the_record_routes(): void
    {
        $unlinkedToken = $this->createSelfToken(User::factory()->employee()->create());
        $recordRoutes = $this->listMeRoutes()->reject(fn (RoutingRoute $route) => collect(self::RECORD_FREE_URI_MARKERS)->contains(fn (string $marker) => str_contains($route->uri(), $marker)));

        foreach ($recordRoutes as $route) {
            $this->app['auth']->forgetGuards();
            $this->withToken($unlinkedToken)->json($route->methods()[0], $this->buildUrl($route))->assertForbidden()->assertExactJson(self::NO_EMPLOYEE_BODY);
        }

        $this->assertCount(33, $recordRoutes);
        $this->app['auth']->forgetGuards();
        $this->withToken($unlinkedToken)->getJson(self::ME_URL.'/notifications')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($unlinkedToken)->putJson(self::ME_URL.'/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 0);
    }

    public function test_teacher_with_a_linked_record_reads_the_profile(): void
    {
        $teacherUser = User::factory()->teacher()->create();
        Employee::factory()->linkedTo($teacherUser)->create();

        $this->withToken($this->createTokenFor($teacherUser))->getJson(self::ME_URL.'/profile')->assertOk()->assertJsonPath('profile.id', $teacherUser->employee->id);
    }
}
