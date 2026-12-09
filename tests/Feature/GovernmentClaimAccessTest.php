<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class GovernmentClaimAccessTest extends TestCase
{
    use InteractsWithGovernmentClaims;
    use RefreshDatabase;

    private const WATCHED_TABLES = ['government_claims', 'government_claim_lines', 'government_collections', 'government_collection_lines', 'journal_entries'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentFixtures();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideGovernmentRoutes(): array
    {
        return [
            'programs' => ['GET', '/government-claims/programs'],
            'eligible students' => ['GET', '/government-claims/eligible-students'],
            'claims list' => ['GET', '/government-claims'],
            'claim show' => ['GET', '/government-claims/1'],
            'claim create' => ['POST', '/government-claims'],
            'claim lines update' => ['PUT', '/government-claims/1/lines'],
            'claim submit' => ['PUT', '/government-claims/1/submit'],
            'claim cancel' => ['PUT', '/government-claims/1/cancel'],
            'collection create' => ['POST', '/government-claims/1/collections'],
            'collection void' => ['PUT', '/government-collections/1/void'],
            'line disallow' => ['PUT', '/government-claim-lines/1/disallow'],
            'line undo disallowance' => ['PUT', '/government-claim-lines/1/undo-disallowance'],
            'report' => ['GET', '/reports/government-receivables'],
        ];
    }

    /** @return array<string, int> */
    private function countWatchedRows(): array
    {
        return array_combine(self::WATCHED_TABLES, array_map(fn (string $table) => DB::table($table)->count(), self::WATCHED_TABLES));
    }

    #[DataProvider('provideGovernmentRoutes')]
    public function test_guest_gets_401(string $method, string $uri): void
    {
        $this->app['auth']->forgetGuards();

        $this->json($method, '/api/mis'.$uri)->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
    }

    #[DataProvider('provideGovernmentRoutes')]
    public function test_registrar_cashier_teacher_and_role_less_get_403(string $method, string $uri): void
    {
        $tokens = [$this->createRegistrarToken(), $this->createCashierToken(), $this->createTeacherToken(), $this->createRoleLessToken()];
        $rowCounts = $this->countWatchedRows();

        foreach ($tokens as $token) {
            $this->sendAs($token, $method, '/api/mis'.$uri)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        }

        $this->assertSame($rowCounts, $this->countWatchedRows());
    }

    public function test_admin_reaches_every_new_route(): void
    {
        foreach (self::provideGovernmentRoutes() as [$method, $uri]) {
            $status = $this->sendAs($this->adminToken, $method, '/api/mis'.$uri)->getStatusCode();

            $this->assertNotContains($status, [401, 403], $method.' '.$uri);
        }
    }
}
