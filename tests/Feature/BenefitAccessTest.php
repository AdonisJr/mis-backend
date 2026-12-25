<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitAccessTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    /** @return Collection<int, LaravelRoute> */
    private function listBenefitRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::BENEFIT_ROUTES, true))->values();
    }

    private function callRoute(LaravelRoute $route, ?string $token): TestResponse
    {
        $this->app->make('auth')->forgetGuards();
        $pendingRequest = $token === null ? $this->withoutToken() : $this->withToken($token);

        return $pendingRequest->json($route->methods()[0], '/'.str_replace('{id}', '1', $route->uri()));
    }

    public function test_the_twenty_routes_carry_the_hr_roles_and_none_is_admin_only(): void
    {
        $benefitRoutes = $this->listBenefitRoutes();

        $this->assertCount(20, $benefitRoutes);

        foreach ($benefitRoutes as $route) {
            $this->assertContains('role:'.implode(',', Role::HR_ROLES), $route->gatherMiddleware(), $route->uri());
            $this->assertNotContains('role:'.Role::ADMIN, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_guests_get_401_on_every_benefit_route(): void
    {
        foreach ($this->listBenefitRoutes() as $route) {
            $this->callRoute($route, null)->assertUnauthorized();
        }
    }

    public function test_other_staff_roles_get_403_with_the_unauthorized_body(): void
    {
        foreach (['registrar', 'cashier', 'accountant', 'teacher', 'employee'] as $roleState) {
            $token = $this->createTokenFor(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach ($this->listBenefitRoutes() as $route) {
                $this->callRoute($route, $token)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
            }
        }
    }

    public function test_student_and_parent_get_403_on_every_benefit_route(): void
    {
        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $token = $this->createTokenFor(User::factory()->{$accountState}()->create());

            foreach ($this->listBenefitRoutes() as $route) {
                $this->callRoute($route, $token)->assertForbidden();
            }
        }
    }

    public function test_hr_and_admin_reach_every_benefit_route(): void
    {
        foreach ([$this->createHrToken(), $this->createHrAdminToken()] as $token) {
            foreach ($this->listBenefitRoutes() as $route) {
                $statusCode = $this->callRoute($route, $token)->getStatusCode();
                $this->assertNotContains($statusCode, [401, 403], $route->uri());
                $this->assertLessThan(500, $statusCode, $route->uri());
            }
        }
    }
}
