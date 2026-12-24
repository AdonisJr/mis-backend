<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class RecruitmentAccessTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private const ROUTE_PREFIX = 'api/mis/hr/';

    /**
     * @return Collection<int, LaravelRoute>
     */
    private function listRecruitmentRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.str_replace(self::ROUTE_PREFIX, '', $route->uri()), self::RECRUITMENT_ROUTES, true))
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

    public function test_the_30_routes_carry_the_hr_roles_and_none_is_admin_only(): void
    {
        $recruitmentRoutes = $this->listRecruitmentRoutes();
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        $this->assertCount(30, $recruitmentRoutes);

        foreach ($recruitmentRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
            $this->assertNotContains('role:'.Role::ADMIN, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_get_401_on_every_recruitment_route(): void
    {
        foreach ($this->listRecruitmentRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_other_staff_roles_get_403_with_the_message_on_every_recruitment_route(): void
    {
        foreach (['registrar', 'cashier', 'accountant', 'employee', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($this->listRecruitmentRoutes() as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }

        $this->withToken($this->switchUser(User::factory()->registrar()->create(['email' => 'body@school.test'])))
            ->getJson(self::JOB_OPENINGS_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_student_and_parent_get_403_on_every_recruitment_route(): void
    {
        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());

            foreach ($this->listRecruitmentRoutes() as $route) {
                $this->assertSame(403, $this->callRoute($route, $accountToken), $accountState.' '.$route->uri());
            }
        }
    }

    public function test_hr_and_admin_reach_every_recruitment_route_without_a_server_error(): void
    {
        foreach ([$this->switchUser(User::factory()->hr()->create(['email' => 'hr@school.test'])), $this->switchUser(User::factory()->admin()->create(['email' => 'admin@school.test']))] as $roleToken) {
            foreach ($this->listRecruitmentRoutes() as $route) {
                $statusCode = $this->callRoute($route, $roleToken);
                $this->assertNotContains($statusCode, [401, 403], $route->uri());
                $this->assertLessThan(500, $statusCode, $route->uri());
            }
        }
    }
}
