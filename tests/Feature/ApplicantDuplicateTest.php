<?php

namespace Tests\Feature;

use App\Models\Applicant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class ApplicantDuplicateTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_an_email_in_another_case_warns_and_the_applicant_is_still_saved(): void
    {
        $existing = Applicant::factory()->create(['email' => 'Maria.Santos@Example.test']);

        $createResponse = $this->postApplicant($this->hrToken, ['last_name' => 'Different', 'birth_date' => null])->assertCreated()
            ->assertJsonCount(1, 'duplicate_warnings')
            ->assertJsonPath('duplicate_warnings.0.id', $existing->id)
            ->assertJsonPath('duplicate_warnings.0.matched_on', ['email']);

        $this->assertSame(self::WARNING_KEYS, array_keys($createResponse->json('duplicate_warnings.0')));
        $this->assertSame(2, Applicant::count());
    }

    public function test_a_trimmed_name_in_another_case_with_the_same_birth_date_warns_and_saves(): void
    {
        $existing = Applicant::factory()->create(['last_name' => '  SANTOS ', 'first_name' => 'maria', 'birth_date' => self::APPLICANT_BIRTH_DATE]);

        $this->postApplicant($this->hrToken, ['email' => 'other@example.test'])->assertCreated()
            ->assertJsonCount(1, 'duplicate_warnings')
            ->assertJsonPath('duplicate_warnings.0.id', $existing->id)
            ->assertJsonPath('duplicate_warnings.0.birth_date', self::APPLICANT_BIRTH_DATE)
            ->assertJsonPath('duplicate_warnings.0.matched_on', ['name_birth_date']);

        $this->assertSame(2, Applicant::count());
    }

    public function test_the_same_name_with_another_birth_date_does_not_warn(): void
    {
        Applicant::factory()->create(['last_name' => self::APPLICANT_LAST_NAME, 'first_name' => self::APPLICANT_FIRST_NAME, 'birth_date' => '1990-01-01']);

        $this->postApplicant($this->hrToken, ['email' => 'other@example.test'])->assertCreated()->assertJsonPath('duplicate_warnings', []);
    }

    public function test_a_missing_birth_date_never_matches_on_the_name(): void
    {
        Applicant::factory()->create(['last_name' => self::APPLICANT_LAST_NAME, 'first_name' => self::APPLICANT_FIRST_NAME, 'birth_date' => null]);

        $this->postApplicant($this->hrToken, ['birth_date' => null, 'email' => 'other@example.test'])->assertCreated()->assertJsonPath('duplicate_warnings', []);
        $this->postApplicant($this->hrToken, ['email' => 'third@example.test'])->assertCreated()->assertJsonPath('duplicate_warnings', []);
    }

    public function test_one_applicant_matching_on_both_reasons_is_one_entry_in_id_order(): void
    {
        $bothMatch = Applicant::factory()->create(['email' => self::APPLICANT_EMAIL, 'last_name' => self::APPLICANT_LAST_NAME, 'first_name' => self::APPLICANT_FIRST_NAME, 'birth_date' => self::APPLICANT_BIRTH_DATE]);
        $emailOnly = Applicant::factory()->create(['email' => self::APPLICANT_EMAIL]);

        $warnings = $this->postApplicant($this->hrToken)->assertCreated()->assertJsonCount(2, 'duplicate_warnings')->json('duplicate_warnings');

        $this->assertSame([$bothMatch->id, $emailOnly->id], array_column($warnings, 'id'));
        $this->assertSame(['email', 'name_birth_date'], $warnings[0]['matched_on']);
        $this->assertSame(['email'], $warnings[1]['matched_on']);
    }

    public function test_an_update_ignores_the_applicant_itself_and_purged_applicants(): void
    {
        $applicant = Applicant::factory()->create(['email' => self::APPLICANT_EMAIL, 'last_name' => self::APPLICANT_LAST_NAME, 'first_name' => self::APPLICANT_FIRST_NAME, 'birth_date' => self::APPLICANT_BIRTH_DATE]);
        Applicant::factory()->purged()->create();

        $this->withToken($this->hrToken)->post(self::APPLICANTS_URL.'/'.$applicant->id, $this->buildApplicantPayload(), self::JSON_HEADERS)
            ->assertOk()->assertJsonPath('duplicate_warnings', []);

        $other = Applicant::factory()->create(['email' => self::APPLICANT_EMAIL]);
        $this->withToken($this->hrToken)->post(self::APPLICANTS_URL.'/'.$applicant->id, $this->buildApplicantPayload(), self::JSON_HEADERS)
            ->assertOk()->assertJsonPath('duplicate_warnings.0.id', $other->id);
    }
}
