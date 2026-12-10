<?php

namespace Tests\Feature;

use App\Models\RequirementType;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class RequirementAccessTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    private const ROUTE_COUNT = 13;

    private const ROLE_MIDDLEWARE = 'role:admin,registrar';

    private RequirementType $requirementType;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFeeFixtures();
        $this->requirementType = $this->createType(self::BAPTISMAL);
        $this->student = Student::factory()->create();
    }

    public function test_guest_gets_401_on_every_requirement_route(): void
    {
        foreach ($this->listRequirementRoutes() as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
        }
    }

    public function test_cashier_accountant_and_teacher_get_403_on_every_requirement_route(): void
    {
        foreach ([User::factory()->cashier(), User::factory()->accountant(), User::factory()->teacher()] as $userFactory) {
            $this->assertForbiddenEverywhere($this->createTokenFor($userFactory->create()));
        }
    }

    public function test_student_and_parent_tokens_get_403_on_every_requirement_route(): void
    {
        $this->assertForbiddenEverywhere($this->createTokenFor(User::factory()->studentAccount()->create()));
        $this->assertForbiddenEverywhere($this->createTokenFor(User::factory()->parentAccount()->create()));
    }

    public function test_registrar_reaches_every_requirement_route(): void
    {
        $registrarToken = $this->createRegistrarToken();

        foreach ($this->listRequirementRoutes() as [$method, $url]) {
            $routeStatus = $this->withToken($registrarToken)->json($method, $url)->status();

            $this->assertNotContains($routeStatus, [401, 403], $method.' '.$url);
        }
    }

    public function test_all_thirteen_routes_carry_the_admin_registrar_role_middleware(): void
    {
        $requirementRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => preg_match('#^api/mis/(requirement-types|students/\{id\}/requirements|reports/missing-requirements)#', $route->uri()) === 1);

        $this->assertCount(self::ROUTE_COUNT, $requirementRoutes);

        foreach ($requirementRoutes as $route) {
            $this->assertContains(self::ROLE_MIDDLEWARE, $route->gatherMiddleware(), $route->uri());
        }
    }

    private function assertForbiddenEverywhere(string $token): void
    {
        foreach ($this->listRequirementRoutes() as [$method, $url]) {
            $this->withToken($token)->json($method, $url)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        }
    }

    /**
     * @return list<array{string, string}>
     */
    private function listRequirementRoutes(): array
    {
        $typeUrl = self::REQUIREMENT_TYPES_URL.'/'.$this->requirementType->id;

        return [
            ['GET', self::REQUIREMENT_TYPES_URL],
            ['GET', $typeUrl],
            ['POST', self::REQUIREMENT_TYPES_URL],
            ['PUT', $typeUrl],
            ['PUT', $typeUrl.'/deactivate'],
            ['PUT', $typeUrl.'/reactivate'],
            ['DELETE', $typeUrl],
            ['GET', $this->checklistUrl($this->student)],
            ['PUT', $this->itemUrl($this->student, $this->requirementType)],
            ['POST', $this->itemUrl($this->student, $this->requirementType, '/file')],
            ['GET', $this->itemUrl($this->student, $this->requirementType, '/file')],
            ['DELETE', $this->itemUrl($this->student, $this->requirementType, '/file')],
            ['GET', self::MISSING_REQUIREMENTS_URL],
        ];
    }
}
