<?php

namespace Tests\Feature;

use App\Models\CashierCloseout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithCloseouts;
use Tests\TestCase;

class CloseoutAccessTest extends TestCase
{
    use InteractsWithCloseouts;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssessmentFixtures();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideRoutes(): array
    {
        return [
            'my day' => ['GET', '/cashier-closeouts/my-day'],
            'my day counts' => ['PUT', '/cashier-closeouts/my-day/counts'],
            'my day submit' => ['PUT', '/cashier-closeouts/my-day/submit'],
            'mine' => ['GET', '/cashier-closeouts/mine'],
            'closeouts list' => ['GET', '/cashier-closeouts'],
            'closeout show' => ['GET', '/cashier-closeouts/1'],
            'closeout verify' => ['PUT', '/cashier-closeouts/1/verify'],
            'closeout reopen' => ['PUT', '/cashier-closeouts/1/reopen'],
            'deposits list' => ['GET', '/bank-deposits'],
            'deposits undeposited' => ['GET', '/bank-deposits/undeposited'],
            'deposit show' => ['GET', '/bank-deposits/1'],
            'deposit create' => ['POST', '/bank-deposits'],
            'deposit void' => ['PUT', '/bank-deposits/1/void'],
        ];
    }

    #[DataProvider('provideRoutes')]
    public function test_guest_gets_401(string $method, string $uri): void
    {
        $this->json($method, '/api/mis'.$uri)
            ->assertUnauthorized()
            ->assertExactJson(self::UNAUTHENTICATED_BODY);

        $this->assertSame(0, CashierCloseout::count());
    }

    #[DataProvider('provideRoutes')]
    public function test_registrar_teacher_and_role_less_get_403(string $method, string $uri): void
    {
        $tokens = [$this->createRegistrarToken(), $this->createTeacherToken(), $this->createRoleLessToken()];

        foreach ($tokens as $token) {
            $this->sendAs($token, $method, '/api/mis'.$uri)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        }

        $this->assertSame(0, CashierCloseout::count());
    }

    public function test_admin_reaches_every_new_route(): void
    {
        foreach (self::provideRoutes() as [$method, $uri]) {
            $status = $this->sendAs($this->adminToken, $method, '/api/mis'.$uri)->status();

            $this->assertNotContains($status, [401, 403, 405], $method.' '.$uri);
        }
    }
}
