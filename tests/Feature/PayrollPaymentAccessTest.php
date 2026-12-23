<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class PayrollPaymentAccessTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    private const PAYMENT_ROUTES = [
        'POST api/mis/hr/payroll-runs/{id}/payments',
        'POST api/mis/hr/payroll-runs/{id}/line-payments',
        'GET api/mis/hr/payroll-runs/{id}/bank-file',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return Collection<int, LaravelRoute> */
    private function listPaymentRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => in_array($route->methods()[0].' '.$route->uri(), self::PAYMENT_ROUTES, true))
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

    public function test_guests_get_401_on_the_three_routes(): void
    {
        $this->assertCount(3, $this->listPaymentRoutes());

        foreach ($this->listPaymentRoutes() as $route) {
            $this->assertSame(401, $this->callRoute($route, null), $route->uri());
        }
    }

    public function test_the_six_other_roles_get_403_on_the_three_routes(): void
    {
        foreach (['registrar', 'cashier', 'accountant', 'teacher', 'studentAccount', 'parentAccount'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create());

            foreach ($this->listPaymentRoutes() as $route) {
                $this->assertSame(403, $this->callRoute($route, $roleToken), $roleState.' '.$route->uri());
            }
        }
    }

    public function test_hr_and_admin_reach_the_three_routes(): void
    {
        $hrToken = $this->switchUser(User::factory()->hr()->create(['email' => 'hr.second@school.test']));
        $adminToken = $this->switchUser(User::factory()->admin()->create(['email' => 'admin.second@school.test']));

        foreach ([$hrToken, $adminToken] as $roleToken) {
            foreach ($this->listPaymentRoutes() as $route) {
                $statusCode = $this->callRoute($route, $roleToken);

                $this->assertNotContains($statusCode, [401, 403], $route->uri());
                $this->assertLessThan(500, $statusCode, $route->uri());
            }
        }
    }

    public function test_the_three_routes_carry_the_hr_roles(): void
    {
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);

        foreach ($this->listPaymentRoutes() as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
        }
    }
}
