<?php

namespace Tests\Feature;

use App\Http\Requests\StorePushTokenRequest;
use App\Models\PushToken;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAttendance;
use Tests\Feature\Concerns\InteractsWithExpoPush;
use Tests\TestCase;

class PushTokenTest extends TestCase
{
    use InteractsWithAttendance;
    use InteractsWithExpoPush;
    use RefreshDatabase;

    private const PUSH_TOKEN_KEYS = ['id', 'token', 'device_name', 'created_at', 'updated_at'];

    private const PHONE = 'Pixel 8';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * @return array<string, array{array<string, mixed>, array<int|string, string>}>
     */
    public static function provideInvalidBodies(): array
    {
        return [
            'missing token' => [['device_name' => self::PHONE], ['token']],
            'not an expo token' => [['token' => 'abc', 'device_name' => self::PHONE], ['token' => StorePushTokenRequest::TOKEN_FORMAT_MESSAGE]],
            'token over 255 characters' => [['token' => 'ExponentPushToken['.str_repeat('a', 237).']', 'device_name' => self::PHONE], ['token']],
            'missing device name' => [['token' => self::DEVICE_A], ['device_name']],
            'device name over 255 characters' => [['token' => self::DEVICE_A, 'device_name' => str_repeat('a', 256)], ['device_name']],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideAccountEndpoints(): array
    {
        return [
            'deactivate' => ['deactivate'],
            'password reset' => ['password'],
        ];
    }

    private function createStudentUser(): User
    {
        return User::factory()->studentAccount()->create();
    }

    private function createParentUser(): User
    {
        return User::factory()->parentAccount()->create();
    }

    /**
     * @return array<string, string>
     */
    private function buildBody(string $token = self::DEVICE_A, string $deviceName = self::PHONE): array
    {
        return ['token' => $token, 'device_name' => $deviceName];
    }

    public function test_a_student_registers_a_token(): void
    {
        $user = $this->createStudentUser();

        $registerResponse = $this->withToken($this->createMobileToken($user))->postJson(self::PUSH_TOKENS_URL, $this->buildBody())->assertCreated();

        $storedToken = PushToken::firstOrFail();
        $this->assertSame(['push_token'], array_keys($registerResponse->json()));
        $this->assertSame(self::PUSH_TOKEN_KEYS, array_keys($registerResponse->json('push_token')));
        $this->assertSame([$user->id, self::DEVICE_A, self::PHONE], [$storedToken->user_id, $storedToken->token, $storedToken->device_name]);
    }

    public function test_a_parent_registers_a_token(): void
    {
        $parent = $this->createParentUser();

        $this->withToken($this->createMobileToken($parent))->postJson(self::PUSH_TOKENS_URL, $this->buildBody())->assertCreated();

        $this->assertSame($parent->id, PushToken::firstOrFail()->user_id);
    }

    public function test_registering_the_same_token_again_refreshes_the_device_name(): void
    {
        $mobileToken = $this->createMobileToken($this->createStudentUser());
        $this->withToken($mobileToken)->postJson(self::PUSH_TOKENS_URL, $this->buildBody())->assertCreated();

        $this->withToken($mobileToken)->postJson(self::PUSH_TOKENS_URL, $this->buildBody(self::DEVICE_A, 'Galaxy S24'))->assertOk();

        $this->assertSame(1, PushToken::count());
        $this->assertSame('Galaxy S24', PushToken::firstOrFail()->device_name);
    }

    public function test_a_token_registered_by_another_user_moves_to_the_caller(): void
    {
        $parent = $this->createParentUser();
        $student = $this->createStudentUser();
        PushToken::factory()->for($parent)->create(['token' => self::DEVICE_A]);

        $this->withToken($this->createMobileToken($student))->postJson(self::PUSH_TOKENS_URL, $this->buildBody())->assertOk();

        $this->assertSame(1, PushToken::count());
        $this->assertSame($student->id, PushToken::firstOrFail()->user_id);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<int|string, string>  $expectedErrors
     */
    #[DataProvider('provideInvalidBodies')]
    public function test_an_invalid_register_body_returns_422(array $body, array $expectedErrors): void
    {
        $this->withToken($this->createMobileToken($this->createStudentUser()))->postJson(self::PUSH_TOKENS_URL, $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($expectedErrors);

        $this->assertSame(0, PushToken::count());
    }

    public function test_a_user_who_must_change_the_password_cannot_register(): void
    {
        $user = User::factory()->parentAccount()->mustChangePassword()->create();

        $this->withToken($this->createMobileToken($user))->postJson(self::PUSH_TOKENS_URL, $this->buildBody())
            ->assertForbidden()
            ->assertExactJson(self::GATE_BODY);
    }

    public function test_a_student_unregisters_a_token(): void
    {
        $student = $this->createStudentUser();
        PushToken::factory()->for($student)->create(['token' => self::DEVICE_A]);

        $this->withToken($this->createMobileToken($student))->deleteJson(self::PUSH_TOKENS_URL, ['token' => self::DEVICE_A])->assertNoContent();

        $this->assertSame(0, PushToken::count());
    }

    public function test_a_parent_unregisters_a_token(): void
    {
        $parent = $this->createParentUser();
        PushToken::factory()->for($parent)->create(['token' => self::DEVICE_A]);

        $this->withToken($this->createMobileToken($parent))->deleteJson(self::PUSH_TOKENS_URL, ['token' => self::DEVICE_A])->assertNoContent();

        $this->assertSame(0, PushToken::count());
    }

    public function test_unregistering_another_users_token_returns_204_and_keeps_it(): void
    {
        $owner = $this->createParentUser();
        PushToken::factory()->for($owner)->create(['token' => self::DEVICE_A]);

        $this->withToken($this->createMobileToken($this->createStudentUser()))->deleteJson(self::PUSH_TOKENS_URL, ['token' => self::DEVICE_A])->assertNoContent();

        $this->assertSame(1, PushToken::count());
    }

    public function test_a_user_who_must_change_the_password_can_still_unregister(): void
    {
        $user = User::factory()->parentAccount()->mustChangePassword()->create();
        PushToken::factory()->for($user)->create(['token' => self::DEVICE_A]);

        $this->withToken($this->createMobileToken($user))->deleteJson(self::PUSH_TOKENS_URL, ['token' => self::DEVICE_A])->assertNoContent();

        $this->assertSame(0, PushToken::count());
    }

    public function test_unregistering_without_a_token_returns_422(): void
    {
        $this->withToken($this->createMobileToken($this->createStudentUser()))->deleteJson(self::PUSH_TOKENS_URL, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);
    }

    public function test_guests_get_401(): void
    {
        $this->postJson(self::PUSH_TOKENS_URL, $this->buildBody())->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
        $this->deleteJson(self::PUSH_TOKENS_URL, ['token' => self::DEVICE_A])->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
    }

    #[DataProvider('provideAccountEndpoints')]
    public function test_staff_changes_to_a_student_account_delete_its_push_tokens(string $endpoint): void
    {
        $student = Student::factory()->create();
        $accountUser = User::factory()->studentAccount($student)->create();
        PushToken::factory()->for($accountUser)->create();
        PushToken::factory()->for($this->createParentUser())->create();

        $this->withToken($this->createRoleToken(Role::ADMIN))->putJson('/api/mis/students/'.$student->id.'/mobile-account/'.$endpoint)->assertOk();

        $this->assertSame(0, $accountUser->pushTokens()->count());
        $this->assertSame(1, PushToken::count());
    }

    #[DataProvider('provideAccountEndpoints')]
    public function test_staff_changes_to_a_parent_account_delete_its_push_tokens(string $endpoint): void
    {
        $parent = $this->createParentUser();
        PushToken::factory()->for($parent)->create();
        PushToken::factory()->for($this->createStudentUser())->create();

        $this->withToken($this->createRoleToken(Role::ADMIN))->putJson('/api/mis/parents/'.$parent->id.'/'.$endpoint)->assertOk();

        $this->assertSame(0, $parent->pushTokens()->count());
        $this->assertSame(1, PushToken::count());
    }
}
