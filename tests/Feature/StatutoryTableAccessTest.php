<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class StatutoryTableAccessTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private const ACTIVATE_URI = 'api/mis/hr/statutory-tables/{id}/activate';

    private const ROUTES = [
        ['GET', '/api/mis/hr/statutory-tables'],
        ['POST', '/api/mis/hr/statutory-tables'],
        ['POST', '/api/mis/hr/statutory-tables/preview'],
        ['GET', '/api/mis/hr/statutory-tables/1'],
        ['PUT', '/api/mis/hr/statutory-tables/1'],
        ['DELETE', '/api/mis/hr/statutory-tables/1'],
        ['PUT', '/api/mis/hr/statutory-tables/1/activate'],
        ['GET', '/api/mis/hr/contribution-timings'],
        ['PUT', '/api/mis/hr/contribution-timings'],
    ];

    private function switchUser(User $user): string
    {
        // the guard keeps the first resolved user for the whole test, so every role starts clean
        $this->app->make('auth')->forgetGuards();

        return $this->createTokenFor($user);
    }

    private function callAll(?string $token): array
    {
        $statusCodes = [];

        foreach (self::ROUTES as [$method, $url]) {
            $pendingRequest = $token === null ? $this : $this->withToken($token);
            $statusCodes[$method.' '.$url] = $pendingRequest->json($method, $url)->getStatusCode();
        }

        return $statusCodes;
    }

    public function test_the_nine_routes_exist(): void
    {
        $registeredRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => str_contains($route->uri(), 'statutory-tables') || str_contains($route->uri(), 'contribution-timings'));

        $this->assertCount(count(self::ROUTES), $registeredRoutes);
    }

    public function test_guests_get_401_on_every_route(): void
    {
        $this->assertSame([401], array_values(array_unique($this->callAll(null))));
    }

    public function test_other_roles_get_403_on_every_route(): void
    {
        foreach (['registrar', 'cashier', 'accountant', 'teacher', 'studentAccount', 'parentAccount'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            $this->assertSame([403], array_values(array_unique($this->callAll($roleToken))), $roleState);
        }
    }

    public function test_hr_reaches_eight_routes_and_is_forbidden_from_activate(): void
    {
        $hrToken = $this->createHrToken();

        foreach ($this->callAll($hrToken) as $routeName => $statusCode) {
            if ($routeName === 'PUT /api/mis/hr/statutory-tables/1/activate') {
                $this->assertSame(403, $statusCode, $routeName);

                continue;
            }

            $this->assertNotContains($statusCode, [401, 403], $routeName);
            $this->assertLessThan(500, $statusCode, $routeName);
        }

        $this->withToken($hrToken)->putJson('/api/mis/hr/statutory-tables/1/activate')->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_admin_reaches_all_nine_routes(): void
    {
        foreach ($this->callAll($this->createHrAdminToken()) as $routeName => $statusCode) {
            $this->assertNotContains($statusCode, [401, 403], $routeName);
            $this->assertLessThan(500, $statusCode, $routeName);
        }
    }

    public function test_only_activate_carries_the_admin_middleware(): void
    {
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);
        $adminMiddleware = 'role:'.Role::ADMIN;
        $registeredRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route) => str_contains($route->uri(), 'statutory-tables') || str_contains($route->uri(), 'contribution-timings'));

        foreach ($registeredRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
            $this->assertSame($route->uri() === self::ACTIVATE_URI, in_array($adminMiddleware, $route->gatherMiddleware(), true), $route->uri());
        }
    }

    public function test_hr_copies_a_draft_and_admin_activates_it(): void
    {
        $seededVersionId = $this->findSeededVersion('sss')->id;
        $hrToken = $this->createHrToken();

        $draftId = $this->withToken($hrToken)->postJson(self::STATUTORY_TABLES_URL, [
            'copy_from_version_id' => $seededVersionId,
            'effective_from' => self::TEST_FROM,
            'source_circular' => self::TEST_CIRCULAR,
        ])->assertCreated()->json('statutory_table.id');

        $adminToken = $this->switchUser(User::factory()->admin()->create(['email' => 'activator@admin.test']));
        $this->withToken($adminToken)->putJson(self::STATUTORY_TABLES_URL.'/'.$draftId.'/activate')->assertOk()->assertJsonPath('statutory_table.status', 'active');
    }
}
