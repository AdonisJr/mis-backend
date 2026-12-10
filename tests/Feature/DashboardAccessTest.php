<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithBillingPosting;
use Tests\Feature\Concerns\InteractsWithDashboard;
use Tests\TestCase;

class DashboardAccessTest extends TestCase
{
    use InteractsWithBillingPosting;
    use InteractsWithDashboard;
    use RefreshDatabase;

    private const ROUTE_ROLES = [
        'attendance' => 'admin,registrar,teacher',
        'enrollment' => 'admin,registrar',
        'collections' => 'admin,cashier,accountant',
        'accounting' => 'admin,accountant',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFeeFixtures();
    }

    /** @return array<string, array{string, string}> */
    public static function provideAllowedRoles(): array
    {
        return [
            'attendance admin' => ['attendance', Role::ADMIN],
            'attendance registrar' => ['attendance', Role::REGISTRAR],
            'attendance teacher' => ['attendance', Role::TEACHER],
            'enrollment admin' => ['enrollment', Role::ADMIN],
            'enrollment registrar' => ['enrollment', Role::REGISTRAR],
            'collections admin' => ['collections', Role::ADMIN],
            'collections accountant' => ['collections', Role::ACCOUNTANT],
            'collections cashier' => ['collections', Role::CASHIER],
            'accounting admin' => ['accounting', Role::ADMIN],
            'accounting accountant' => ['accounting', Role::ACCOUNTANT],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function provideExcludedRoles(): array
    {
        return [
            'attendance cashier' => ['attendance', Role::CASHIER],
            'attendance accountant' => ['attendance', Role::ACCOUNTANT],
            'enrollment cashier' => ['enrollment', Role::CASHIER],
            'enrollment accountant' => ['enrollment', Role::ACCOUNTANT],
            'enrollment teacher' => ['enrollment', Role::TEACHER],
            'collections registrar' => ['collections', Role::REGISTRAR],
            'collections teacher' => ['collections', Role::TEACHER],
            'accounting registrar' => ['accounting', Role::REGISTRAR],
            'accounting cashier' => ['accounting', Role::CASHIER],
            'accounting teacher' => ['accounting', Role::TEACHER],
        ];
    }

    /** @return array<string, array{string}> */
    public static function provideGroups(): array
    {
        return array_map(fn (string $group) => [$group], array_combine(array_keys(self::ROUTE_ROLES), array_keys(self::ROUTE_ROLES)));
    }

    #[DataProvider('provideAllowedRoles')]
    public function test_allowed_role_gets_200(string $group, string $roleName): void
    {
        $this->fetchDashboard($this->createDashboardRoleToken($roleName), $group)->assertOk()->assertJsonStructure([$group]);
    }

    #[DataProvider('provideExcludedRoles')]
    public function test_excluded_employee_role_gets_403(string $group, string $roleName): void
    {
        $this->fetchDashboard($this->createDashboardRoleToken($roleName), $group)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    /** @return array<string, array{string, string}> */
    public static function provideMobileAccounts(): array
    {
        $accounts = [];

        foreach (array_keys(self::ROUTE_ROLES) as $group) {
            $accounts[$group.' student'] = [$group, 'student'];
            $accounts[$group.' parent'] = [$group, 'parent'];
        }

        return $accounts;
    }

    #[DataProvider('provideMobileAccounts')]
    public function test_mobile_role_gets_403(string $group, string $accountKind): void
    {
        $account = $accountKind === 'student' ? User::factory()->studentAccount()->create() : User::factory()->parentAccount()->create();

        $this->fetchDashboard($this->createTokenFor($account), $group)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    #[DataProvider('provideGroups')]
    public function test_role_less_user_gets_403(string $group): void
    {
        $this->fetchDashboard($this->createRoleLessToken(), $group)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    #[DataProvider('provideGroups')]
    public function test_guest_gets_401(string $group): void
    {
        $this->getJson(self::DASHBOARD_URL.'/'.$group)->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
    }

    public function test_dashboard_routes_use_their_role_groups(): void
    {
        $dashboardRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/mis/dashboard/'));

        $this->assertCount(4, $dashboardRoutes);

        foreach (self::ROUTE_ROLES as $group => $roleList) {
            $route = $dashboardRoutes->first(fn (RoutingRoute $candidate) => $candidate->uri() === 'api/mis/dashboard/'.$group);

            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $this->assertContains('role:'.$roleList, $route->gatherMiddleware());
        }
    }

    public function test_multi_role_user_reaches_the_union(): void
    {
        $token = $this->createDashboardRoleToken(Role::REGISTRAR, Role::CASHIER);

        $this->fetchDashboard($token, 'attendance')->assertOk();
        $this->fetchDashboard($token, 'enrollment')->assertOk();
        $this->fetchDashboard($token, 'collections')->assertOk()->assertJsonPath('collections.scope', 'own');
        $this->fetchDashboard($token, 'accounting')->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }
}
