<?php

namespace Tests\Feature;

use App\Http\Requests\UpdateEmployerProfileRequest;
use App\Models\Employee;
use App\Models\EmployerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithGovernmentReports;
use Tests\TestCase;

class EmployerProfileTest extends TestCase
{
    use InteractsWithGovernmentReports;
    use RefreshDatabase;

    private const PROFILE_KEYS = [
        'registered_name', 'address', 'zip_code', 'tin', 'branch_code', 'rdo_code', 'sss_employer_no', 'philhealth_pen', 'pagibig_employer_id',
        'signatory_name', 'signatory_title', 'is_complete', 'updated_by', 'updated_at',
    ];

    private const BODY = [
        'registered_name' => 'Sample School Inc.', 'address' => '1 Main Street, Sample City', 'zip_code' => '9000',
        'tin' => '123456789', 'branch_code' => '000', 'rdo_code' => '043',
        'sss_employer_no' => '0391234567', 'philhealth_pen' => '123456789012', 'pagibig_employer_id' => '123456789012',
        'signatory_name' => 'Sam Signer', 'signatory_title' => 'School Director',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentReports();
    }

    public function test_the_profile_starts_empty_and_incomplete(): void
    {
        $response = $this->actAsAdmin()->getJson(self::EMPLOYER_PROFILE_URL)->assertOk();

        $this->assertSame(self::PROFILE_KEYS, array_keys($response->json('employer_profile')));
        $this->assertSame([], array_filter($response->json('employer_profile'), fn ($value, $key) => in_array($key, EmployerProfile::HEADER_FIELDS, true) && $value !== null, ARRAY_FILTER_USE_BOTH));
        $response->assertJsonPath('employer_profile.is_complete', false)->assertJsonPath('employer_profile.updated_by', null);

        $this->createMarchFixture();
        $employer = $this->actAsHr()->getJson(self::SSS_LIST_URL.self::MARCH_QUERY)->assertOk()->json('sss_contribution_list.employer');

        $this->assertSame([...EmployerProfile::HEADER_FIELDS, 'is_complete'], array_keys($employer));
        $this->assertFalse($employer['is_complete']);
        $this->assertNull($employer['tin']);
    }

    public function test_admin_saves_the_profile_with_formatted_numbers(): void
    {
        $admin = User::factory()->admin()->create();
        $body = [...self::BODY, 'tin' => '123-456 789', 'sss_employer_no' => '03-9123456-7', 'philhealth_pen' => '12 345678901 2', 'pagibig_employer_id' => '1234-5678-9012', 'rdo_code' => '21a'];

        $response = $this->actAsUser($admin)->putJson(self::EMPLOYER_PROFILE_URL, $body)->assertOk();

        $response->assertJsonPath('employer_profile.tin', '123-456-789')
            ->assertJsonPath('employer_profile.sss_employer_no', '03-9123456-7')
            ->assertJsonPath('employer_profile.philhealth_pen', '12-345678901-2')
            ->assertJsonPath('employer_profile.pagibig_employer_id', '1234-5678-9012')
            ->assertJsonPath('employer_profile.rdo_code', '21A')
            ->assertJsonPath('employer_profile.branch_code', '000')
            ->assertJsonPath('employer_profile.is_complete', true)
            ->assertJsonPath('employer_profile.updated_by', ['id' => $admin->id, 'name' => $admin->name]);
        $this->assertSame(self::PROFILE_KEYS, array_keys($response->json('employer_profile')));
        $this->assertDatabaseHas('employer_profiles', ['tin' => '123-456-789', 'updated_by' => $admin->id]);

        $this->actAsUser($admin)->putJson(self::EMPLOYER_PROFILE_URL, [...self::BODY, 'registered_name' => 'Renamed School', 'zip_code' => null])->assertOk()
            ->assertJsonPath('employer_profile.registered_name', 'Renamed School')->assertJsonPath('employer_profile.zip_code', null)->assertJsonPath('employer_profile.is_complete', true);
        $this->assertSame(1, EmployerProfile::count());
        $this->actAsUser($admin)->getJson(self::EMPLOYER_PROFILE_URL)->assertOk()->assertJsonPath('employer_profile.tin', '123-456-789');
    }

    public function test_the_profile_body_is_validated(): void
    {
        $messageCases = [
            ['tin', 'ABC', UpdateEmployerProfileRequest::TIN_MESSAGE], ['tin', '12345678', UpdateEmployerProfileRequest::TIN_MESSAGE],
            ['branch_code', '1234', UpdateEmployerProfileRequest::BRANCH_CODE_MESSAGE], ['rdo_code', 'ABC', UpdateEmployerProfileRequest::RDO_CODE_MESSAGE],
            ['sss_employer_no', '0391234567890', UpdateEmployerProfileRequest::SSS_EMPLOYER_NO_MESSAGE], ['philhealth_pen', '12345678901', UpdateEmployerProfileRequest::PHILHEALTH_PEN_MESSAGE],
            ['pagibig_employer_id', '12345678901A', UpdateEmployerProfileRequest::PAGIBIG_EMPLOYER_ID_MESSAGE], ['zip_code', '90000', UpdateEmployerProfileRequest::ZIP_CODE_MESSAGE],
        ];

        foreach ($messageCases as [$field, $value, $message]) {
            $this->actAsAdmin()->putJson(self::EMPLOYER_PROFILE_URL, [...self::BODY, $field => $value])->assertUnprocessable()->assertJsonPath('errors.'.$field.'.0', $message);
        }

        $this->actAsAdmin()->putJson(self::EMPLOYER_PROFILE_URL, [])->assertUnprocessable()
            ->assertJsonValidationErrors(EmployerProfile::REQUIRED_FIELDS)->assertJsonMissingValidationErrors('zip_code');
        $this->actAsAdmin()->putJson(self::EMPLOYER_PROFILE_URL, [...self::BODY, 'registered_name' => str_repeat('a', 151), 'signatory_title' => str_repeat('a', 101)])->assertUnprocessable()
            ->assertJsonValidationErrors(['registered_name', 'signatory_title']);
        $this->assertNull(EmployerProfile::findCurrent()->tin);
    }

    public function test_only_admin_reads_and_updates_the_profile(): void
    {
        $this->getJson(self::EMPLOYER_PROFILE_URL)->assertUnauthorized();
        $this->putJson(self::EMPLOYER_PROFILE_URL, self::BODY)->assertUnauthorized();

        foreach (['hr', 'accountant', 'registrar', 'cashier', 'teacher', 'studentAccount', 'parentAccount'] as $roleState) {
            $roleUser = User::factory()->{$roleState}()->create();
            $this->actAsUser($roleUser)->getJson(self::EMPLOYER_PROFILE_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
            $this->actAsUser($roleUser)->putJson(self::EMPLOYER_PROFILE_URL, self::BODY)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        }

        $this->assertNull(EmployerProfile::findCurrent()->tin);
        $this->actAsAdmin()->getJson(self::EMPLOYER_PROFILE_URL)->assertOk();
    }

    public function test_a_saved_profile_is_the_header_of_every_report(): void
    {
        $this->createMarchFixture();
        $this->createBasicYearLine(Employee::factory()->create(), '2091-02-28', '1000.00');
        $expected = $this->fillEmployerProfile()->describeHeader();

        $this->assertTrue($expected['is_complete']);

        foreach ($this->listMonthlyUrls() as $url) {
            $report = current($this->actAsHr()->getJson($url.self::MARCH_QUERY)->assertOk()->json());
            $this->assertSame($expected, $report['employer'], $url);
        }

        foreach ([self::BIR_2316_URL, self::ALPHALIST_URL] as $url) {
            $report = current($this->actAsHr()->getJson($url.'?year=2091')->assertOk()->json());
            $this->assertSame($expected, $report['employer'], $url);
        }
    }
}
