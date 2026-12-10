<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class DisbursementAccessTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    private const UNAUTHENTICATED_BODY = ['message' => 'Unauthenticated.'];

    private const GUARDED_TABLES = ['payees', 'disbursement_vouchers', 'disbursement_voucher_lines', 'journal_entries'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideDisbursementRoutes(): array
    {
        return [
            'payees list' => ['GET', '/payees'],
            'payee show' => ['GET', '/payees/{payee}'],
            'payee create' => ['POST', '/payees'],
            'payee update' => ['PUT', '/payees/{payee}'],
            'payee deactivate' => ['PUT', '/payees/{payee}/deactivate'],
            'payee reactivate' => ['PUT', '/payees/{payee}/reactivate'],
            'payee delete' => ['DELETE', '/payees/{payee}'],
            'vouchers list' => ['GET', '/disbursement-vouchers'],
            'voucher show' => ['GET', '/disbursement-vouchers/{voucher}'],
            'voucher create' => ['POST', '/disbursement-vouchers'],
            'voucher update' => ['PUT', '/disbursement-vouchers/{voucher}'],
            'voucher approve' => ['PUT', '/disbursement-vouchers/{voucher}/approve'],
            'voucher release' => ['PUT', '/disbursement-vouchers/{voucher}/release'],
            'voucher cancel' => ['PUT', '/disbursement-vouchers/{voucher}/cancel'],
            'voucher void' => ['PUT', '/disbursement-vouchers/{voucher}/void'],
            'check register' => ['GET', '/reports/check-register'],
        ];
    }

    /** @return array<string, int> */
    private function createFixtureIds(): array
    {
        $payee = $this->createPayee();
        $voucher = $this->createDraft($this->accountantToken, $this->buildVoucherPayload($payee['id']))->assertCreated()->json('disbursement_voucher');

        return ['payee' => $payee['id'], 'voucher' => $voucher['id']];
    }

    private function buildUri(string $uriPattern, array $fixtureIds): string
    {
        return '/api/mis'.str_replace(['{payee}', '{voucher}'], [$fixtureIds['payee'], $fixtureIds['voucher']], $uriPattern);
    }

    /** @return list<array<int, object>> */
    private function snapshotGuardedTables(): array
    {
        return array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), self::GUARDED_TABLES);
    }

    #[DataProvider('provideDisbursementRoutes')]
    public function test_guest_gets_401(string $method, string $uriPattern): void
    {
        $fixtureIds = $this->createFixtureIds();
        $snapshot = $this->snapshotGuardedTables();
        $this->app['auth']->forgetGuards();
        $this->withoutToken();

        $this->json($method, $this->buildUri($uriPattern, $fixtureIds))->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);

        $this->assertEquals($snapshot, $this->snapshotGuardedTables());
    }

    #[DataProvider('provideDisbursementRoutes')]
    public function test_registrar_cashier_teacher_and_role_less_get_403(string $method, string $uriPattern): void
    {
        $fixtureIds = $this->createFixtureIds();
        $snapshot = $this->snapshotGuardedTables();
        $excludedTokens = [$this->createRegistrarToken(), $this->createCashierToken(), $this->createTeacherToken(), $this->createRoleLessToken()];

        foreach ($excludedTokens as $excludedToken) {
            $this->sendAs($excludedToken, $method, $this->buildUri($uriPattern, $fixtureIds), ['void_reason' => 'x', 'release_date' => self::TODAY])
                ->assertForbidden()
                ->assertExactJson(self::FORBIDDEN_BODY);
        }

        $this->assertEquals($snapshot, $this->snapshotGuardedTables());
    }

    public function test_admin_reaches_every_new_route(): void
    {
        $fixtureIds = $this->createFixtureIds();

        foreach (self::provideDisbursementRoutes() as [$method, $uriPattern]) {
            $status = $this->sendAs($this->adminToken, $method, $this->buildUri($uriPattern, $fixtureIds))->status();

            $this->assertNotContains($status, [401, 403], $method.' '.$uriPattern);
        }
    }

    public function test_accountant_reaches_all_but_approve(): void
    {
        $fixtureIds = $this->createFixtureIds();

        foreach (self::provideDisbursementRoutes() as [$method, $uriPattern]) {
            $response = $this->sendAs($this->accountantToken, $method, $this->buildUri($uriPattern, $fixtureIds));

            if (str_ends_with($uriPattern, '/approve')) {
                $response->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);

                continue;
            }

            $this->assertNotContains($response->status(), [401, 403], $method.' '.$uriPattern);
        }
    }
}
