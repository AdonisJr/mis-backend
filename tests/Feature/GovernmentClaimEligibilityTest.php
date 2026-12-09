<?php

namespace Tests\Feature;

use App\Http\Requests\ListEligibleGovernmentStudentsRequest;
use App\Models\DiscountType;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class GovernmentClaimEligibilityTest extends TestCase
{
    use InteractsWithGovernmentClaims;
    use RefreshDatabase;

    private const ELIGIBLE_URL = self::CLAIMS_URL.'/eligible-students';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentFixtures();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideBadQueries(): array
    {
        return ['missing year' => ['missing year'], 'school source type' => ['school source type'], 'non numeric type' => ['non numeric type']];
    }

    /** @param  array<string, mixed>  $query */
    private function fetchEligible(array $query = []): TestResponse
    {
        return $this->sendAs($this->adminToken, 'GET', self::ELIGIBLE_URL.'?'.http_build_query([
            'school_year_id' => $this->schoolYear->id,
            'discount_type_id' => $this->escType->id,
            ...$query,
        ]));
    }

    public function test_eligible_students_list_current_amount_and_reference(): void
    {
        $second = $this->assessGrantee($this->escType);
        $first = $this->assessGrantee($this->escType);
        Student::whereKey($first->id)->update(['last_name' => 'Aaron']);
        Student::whereKey($second->id)->update(['last_name' => 'Zulu']);

        $response = $this->fetchEligible()->assertOk();

        $this->assertSame(['eligible_students', 'eligible_total'], array_keys($response->json()));
        $this->assertSame([$first->id, $second->id], array_column(array_column($response->json('eligible_students'), 'student'), 'id'));
        $this->assertSame(['student', 'assessment_id', 'government_amount', 'reference_no'], array_keys($response->json('eligible_students.0')));
        $this->assertSame(['id', 'lrn', 'first_name', 'middle_name', 'last_name'], array_keys($response->json('eligible_students.0.student')));
        $response->assertJsonPath('eligible_students.0.government_amount', self::ESC_VALUE)->assertJsonPath('eligible_total', '18000.00');
    }

    public function test_students_of_another_government_type_are_excluded(): void
    {
        $voucherType = DiscountType::factory()->government()->create(['name' => 'SHS Voucher', 'value' => '5000.00', 'stages' => $this->escType->stages]);
        $this->assessGrantee($this->escType);
        $this->assessGrantee($voucherType);

        $this->fetchEligible()->assertOk()->assertJsonCount(1, 'eligible_students');
        $this->fetchEligible(['discount_type_id' => $voucherType->id])->assertOk()->assertJsonPath('eligible_total', '5000.00');
    }

    public function test_students_on_a_non_cancelled_claim_are_excluded_until_it_is_cancelled(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->createClaim([$student->id]);

        $this->fetchEligible()->assertOk()->assertJsonCount(0, 'eligible_students');

        $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.$claim['id'].'/cancel')->assertOk();

        $this->fetchEligible()->assertOk()->assertJsonCount(1, 'eligible_students');
    }

    public function test_superseded_assessments_are_not_used(): void
    {
        $student = $this->assessGrantee($this->escType);
        $this->escType->forceFill(['value' => self::REVISED_VALUE])->save();
        $assessmentId = $this->fetchEligible()->json('eligible_students.0.assessment_id');

        $this->postReassess($assessmentId, $this->cashPlan)->assertCreated();

        $response = $this->fetchEligible()->assertOk()->assertJsonCount(1, 'eligible_students');
        $this->assertNotSame($assessmentId, $response->json('eligible_students.0.assessment_id'));
        $response->assertJsonPath('eligible_students.0.government_amount', self::REVISED_VALUE)->assertJsonPath('eligible_students.0.student.id', $student->id);
    }

    public function test_zero_applied_amount_is_excluded(): void
    {
        $student = $this->createEnrolledStudent('JHS');
        $this->assignType($student, $this->escType);

        $this->fetchEligible()->assertOk()->assertJsonCount(0, 'eligible_students')->assertJsonPath('eligible_total', '0.00');
    }

    public function test_programs_list_only_government_types(): void
    {
        $inactive = DiscountType::factory()->government()->inactive()->create(['name' => 'Aaa Program']);
        DiscountType::factory()->create(['name' => 'School discount']);

        $response = $this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL.'/programs')->assertOk();

        $this->assertSame(['government_programs'], array_keys($response->json()));
        $this->assertSame([$inactive->id, $this->escType->id], array_column($response->json('government_programs'), 'id'));
        $this->assertSame(['id', 'name', 'is_active'], array_keys($response->json('government_programs.0')));
        $this->assertSame([false, true], array_column($response->json('government_programs'), 'is_active'));
    }

    #[DataProvider('provideBadQueries')]
    public function test_eligible_rejects_bad_query(string $case): void
    {
        $schoolType = DiscountType::factory()->create();

        match ($case) {
            'missing year' => $this->sendAs($this->adminToken, 'GET', self::ELIGIBLE_URL.'?discount_type_id='.$this->escType->id)
                ->assertUnprocessable()->assertJsonValidationErrors(['school_year_id']),
            'school source type' => $this->fetchEligible(['discount_type_id' => $schoolType->id])
                ->assertUnprocessable()->assertJsonValidationErrors(['discount_type_id' => ListEligibleGovernmentStudentsRequest::NOT_GOVERNMENT_MESSAGE]),
            'non numeric type' => $this->fetchEligible(['discount_type_id' => 'abc'])
                ->assertUnprocessable()->assertJsonValidationErrors(['discount_type_id']),
        };
    }
}
