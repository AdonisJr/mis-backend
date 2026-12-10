<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class AccountingPeriodAccessTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    private const ADMIN_ONLY_ROUTES = [
        ['POST', self::REOPEN_URL],
        ['POST', self::POST_YEAR_END_URL],
        ['POST', self::UNDO_URL],
    ];

    private const ACCOUNTING_ROUTES = [
        ['GET', self::PERIODS_URL],
        ['POST', self::CLOSE_URL],
        ['POST', self::PREPARE_URL],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideNewRoutes(): array
    {
        return [
            'list periods' => ['GET', self::PERIODS_URL],
            'close period' => ['POST', self::CLOSE_URL],
            'reopen period' => ['POST', self::REOPEN_URL],
            'prepare year end' => ['POST', self::PREPARE_URL],
            'post year end' => ['POST', self::POST_YEAR_END_URL],
            'undo year end' => ['POST', self::UNDO_URL],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function countTableRows(): array
    {
        return [
            'accounting_periods' => DB::table('accounting_periods')->count(),
            'year_end_closes' => DB::table('year_end_closes')->count(),
            'journal_entries' => DB::table('journal_entries')->count(),
        ];
    }

    #[DataProvider('provideNewRoutes')]
    public function test_guest_gets_401(string $method, string $uri): void
    {
        $this->json($method, $uri, ['year' => 2030, 'month' => 1, 'reason' => 'x'])
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    #[DataProvider('provideNewRoutes')]
    public function test_registrar_cashier_teacher_and_role_less_get_403(string $method, string $uri): void
    {
        $tablesBefore = $this->countTableRows();
        $tokens = [$this->createRegistrarToken(), $this->createCashierToken(), $this->createTeacherToken(), $this->createRoleLessToken()];

        foreach ($tokens as $token) {
            $this->sendAs($token, $method, $uri, ['year' => 2030, 'month' => 1, 'reason' => 'x'])->assertForbidden()->assertExactJson(['message' => 'Unauthorized']);
        }

        $this->assertSame($tablesBefore, $this->countTableRows());
    }

    public function test_admin_reaches_every_new_route(): void
    {
        foreach ([...self::ACCOUNTING_ROUTES, ...self::ADMIN_ONLY_ROUTES] as [$method, $uri]) {
            $status = $this->sendAs($this->adminToken, $method, $uri, ['year' => 2030, 'month' => 1, 'reason' => 'x'])->getStatusCode();

            $this->assertNotContains($status, [401, 403], $method.' '.$uri);
        }
    }

    public function test_accountant_reaches_all_but_admin_routes(): void
    {
        foreach (self::ACCOUNTING_ROUTES as [$method, $uri]) {
            $status = $this->sendAs($this->accountantToken, $method, $uri, ['year' => 2030, 'month' => 12])->getStatusCode();
            $this->assertNotContains($status, [401, 403], $method.' '.$uri);
        }

        $tablesBefore = $this->countTableRows();

        foreach (self::ADMIN_ONLY_ROUTES as [$method, $uri]) {
            $this->sendAs($this->accountantToken, $method, $uri, ['year' => 2030, 'month' => 1, 'reason' => 'x'])->assertForbidden();
        }

        $this->assertSame($tablesBefore, $this->countTableRows());
    }
}
