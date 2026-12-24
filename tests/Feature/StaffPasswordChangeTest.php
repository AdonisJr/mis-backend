<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class StaffPasswordChangeTest extends TestCase
{
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const PASSWORD_URL = '/api/mis/password';

    private const TEMPORARY_PASSWORD = 'Temp-pass-1';

    private const NEW_PASSWORD = 'brand-new-pass-1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function createFlaggedUser(): User
    {
        $flaggedUser = $this->createSelfServiceUser();
        $flaggedUser->forceFill(['password' => self::TEMPORARY_PASSWORD, 'must_change_password' => true])->save();

        return $flaggedUser;
    }

    public function test_login_carries_the_must_change_password_flag(): void
    {
        $flaggedUser = $this->createFlaggedUser();

        $this->postJson('/api/mis/login', ['email' => $flaggedUser->email, 'password' => self::TEMPORARY_PASSWORD])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true);
    }

    public function test_flagged_user_gets_the_gate_body_on_gated_routes(): void
    {
        $flaggedToken = $this->createSelfToken($this->createFlaggedUser());

        $this->withToken($flaggedToken)->getJson(self::ME_URL.'/profile')->assertForbidden()->assertExactJson(self::PASSWORD_GATE_BODY);
        $this->withToken($flaggedToken)->getJson(self::ME_URL.'/notifications')->assertForbidden()->assertExactJson(self::PASSWORD_GATE_BODY);
    }

    public function test_flagged_hr_user_is_gated_on_hr_routes_and_a_role_refusal_comes_first(): void
    {
        $flaggedHr = User::factory()->hr()->create();
        $flaggedHr->forceFill(['must_change_password' => true])->save();
        $flaggedToken = $this->createTokenFor($flaggedHr);
        $flaggedEmployee = $this->createSelfServiceUser();
        $flaggedEmployee->forceFill(['must_change_password' => true])->save();

        $this->withToken($flaggedToken)->getJson(self::HR_EMPLOYEES_URL)->assertForbidden()->assertExactJson(self::PASSWORD_GATE_BODY);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->createTokenFor($flaggedEmployee))->getJson(self::HR_EMPLOYEES_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }

    public function test_the_session_group_stays_open_to_a_flagged_user(): void
    {
        $flaggedToken = $this->createSelfToken($this->createFlaggedUser());

        $this->withToken($flaggedToken)->getJson('/api/mis/user')->assertOk()->assertJsonPath('user.must_change_password', true);
        $this->withToken($flaggedToken)->postJson('/api/mis/logout')->assertNoContent();
    }

    public function test_change_clears_the_flag_and_opens_the_gate(): void
    {
        $flaggedToken = $this->createSelfToken($this->createFlaggedUser());

        $this->withToken($flaggedToken)
            ->putJson(self::PASSWORD_URL, ['current_password' => self::TEMPORARY_PASSWORD, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($flaggedToken)->getJson(self::ME_URL.'/profile')->assertOk();
    }

    public function test_change_signs_out_every_other_token(): void
    {
        $flaggedUser = $this->createFlaggedUser();
        $olderToken = $this->createSelfToken($flaggedUser);
        $changingToken = $this->createSelfToken($flaggedUser);

        $this->withToken($changingToken)
            ->putJson(self::PASSWORD_URL, ['current_password' => self::TEMPORARY_PASSWORD, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($olderToken)->getJson('/api/mis/user')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($changingToken)->getJson('/api/mis/user')->assertOk();
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function provideInvalidChanges(): array
    {
        return [
            'wrong current password' => [['current_password' => 'not-the-password', 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD], 'current_password'],
            'unconfirmed' => [['current_password' => self::TEMPORARY_PASSWORD, 'password' => self::NEW_PASSWORD, 'password_confirmation' => 'something-else-1'], 'password'],
            'same as current' => [['current_password' => self::TEMPORARY_PASSWORD, 'password' => self::TEMPORARY_PASSWORD, 'password_confirmation' => self::TEMPORARY_PASSWORD], 'password'],
            'too short' => [['current_password' => self::TEMPORARY_PASSWORD, 'password' => 'short', 'password_confirmation' => 'short'], 'password'],
        ];
    }

    /** @param  array<string, string>  $invalidBody */
    #[DataProvider('provideInvalidChanges')]
    public function test_change_validation(array $invalidBody, string $errorField): void
    {
        $flaggedUser = $this->createFlaggedUser();

        $this->withToken($this->createSelfToken($flaggedUser))->putJson(self::PASSWORD_URL, $invalidBody)->assertUnprocessable()->assertJsonValidationErrors($errorField);
        $this->assertTrue($flaggedUser->refresh()->must_change_password);
    }

    public function test_guest_gets_401_and_a_mobile_login_gets_403(): void
    {
        $this->putJson(self::PASSWORD_URL, [])->assertUnauthorized();
        $this->withToken($this->createTokenFor(User::factory()->studentAccount()->create()))->putJson(self::PASSWORD_URL, [])->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }
}
