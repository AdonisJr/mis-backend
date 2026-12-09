<?php

namespace Tests\Feature;

use App\Http\Controllers\GovernmentClaimController;
use App\Http\Requests\ListEligibleGovernmentStudentsRequest;
use App\Models\DiscountType;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class GovernmentClaimLifecycleTest extends TestCase
{
    use InteractsWithGovernmentClaims;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentFixtures();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideBadInput(): array
    {
        return [
            'empty student ids' => ['empty student ids'],
            'duplicate id' => ['duplicate id'],
            'tomorrow claim date' => ['tomorrow claim date'],
            'long reference' => ['long reference'],
            'missing claim date' => ['missing claim date'],
            'too many ids' => ['too many ids'],
        ];
    }

    public function test_create_snapshots_lines_and_numbers_the_claim(): void
    {
        $first = $this->assessGrantee($this->escType);
        $second = $this->assessGrantee($this->escType);

        $response = $this->postClaim([$second->id, $first->id], ['reference_no' => 'ESC-2030', 'remarks' => 'First batch'])->assertCreated();

        $claim = $response->json('government_claim');
        $this->assertSame(self::CLAIM_KEYS, array_keys($claim));
        $this->assertSame(self::LINE_KEYS, array_keys($claim['lines'][0]));
        $this->assertSame(['GC-000001', 'draft', 2, '18000.00', '0.00', '0.00', '18000.00'], [
            $claim['claim_number'], $claim['status'], $claim['line_count'], $claim['claimed_total'], $claim['collected_total'], $claim['disallowed_total'], $claim['open_total'],
        ]);
        $this->assertSame([$second->id, $first->id], array_column(array_column($claim['lines'], 'student'), 'id'));
        $this->assertSame(['9000.00', '9000.00', 'open', false], [$claim['lines'][0]['claimed_amount'], $claim['lines'][0]['current_amount'], $claim['lines'][0]['status'], $claim['lines'][0]['is_changed_after_claim']]);
        $this->assertSame([true, true, true, false, false], [$claim['can_edit_lines'], $claim['can_submit'], $claim['can_cancel'], $claim['can_record_collection'], $claim['can_disallow_lines']]);
        $this->assertSame(['ESC-2030', 'First batch'], [$claim['reference_no'], $claim['remarks']]);
        $this->assertSame($claim['lines'][0]['assessment_id'], $claim['lines'][0]['current_assessment_id']);
    }

    public function test_create_refuses_an_ineligible_student(): void
    {
        $eligible = $this->assessGrantee($this->escType);
        $ineligible = $this->createEnrolledStudent('JHS');

        $this->postClaim([$eligible->id, $ineligible->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['student_ids.1' => GovernmentClaimController::NOT_ELIGIBLE_MESSAGE]);

        $this->assertSame(0, GovernmentClaim::count());
    }

    public function test_create_refuses_a_school_type(): void
    {
        $student = $this->assessGrantee($this->escType);
        $schoolType = DiscountType::factory()->create();

        $this->postClaim([$student->id], ['discount_type_id' => $schoolType->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_type_id' => ListEligibleGovernmentStudentsRequest::NOT_GOVERNMENT_MESSAGE]);
    }

    #[DataProvider('provideBadInput')]
    public function test_create_rejects_bad_input(string $case): void
    {
        $student = $this->assessGrantee($this->escType);

        [$studentIds, $fields, $errorKey] = match ($case) {
            'empty student ids' => [[], [], 'student_ids'],
            'duplicate id' => [[$student->id, $student->id], [], 'student_ids.0'],
            'tomorrow claim date' => [[$student->id], ['claim_date' => '2030-07-16'], 'claim_date'],
            'long reference' => [[$student->id], ['reference_no' => str_repeat('a', 51)], 'reference_no'],
            'missing claim date' => [[$student->id], ['claim_date' => null], 'claim_date'],
            'too many ids' => [range(1, GovernmentClaim::MAX_LINES + 1), [], 'student_ids'],
        };

        $this->postClaim($studentIds, $fields)->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        $this->assertSame(0, GovernmentClaim::count());
    }

    public function test_update_lines_adds_and_removes_students_and_keeps_the_kept_snapshot(): void
    {
        $kept = $this->assessGrantee($this->escType);
        $removed = $this->assessGrantee($this->escType);
        $added = $this->assessGrantee($this->escType);
        $claim = $this->createClaim([$kept->id, $removed->id]);
        $keptLineId = $claim['lines'][0]['id'];

        $response = $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.$claim['id'].'/lines', ['student_ids' => [$kept->id, $added->id]])->assertOk();

        $lines = $response->json('government_claim.lines');
        $this->assertSame([$kept->id, $added->id], array_column(array_column($lines, 'student'), 'id'));
        $this->assertSame($keptLineId, $lines[0]['id']);
        $this->assertSame(0, GovernmentClaimLine::where('student_id', $removed->id)->count());
        $response->assertJsonPath('government_claim.claimed_total', '18000.00');
    }

    public function test_update_lines_refuses_an_ineligible_student_and_changes_nothing(): void
    {
        $kept = $this->assessGrantee($this->escType);
        $claim = $this->createClaim([$kept->id]);
        $ineligible = $this->createEnrolledStudent('JHS');

        $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.$claim['id'].'/lines', ['student_ids' => [$ineligible->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['student_ids.0' => GovernmentClaimController::NOT_ELIGIBLE_MESSAGE]);

        $this->assertSame(1, GovernmentClaimLine::count());
    }

    public function test_update_lines_is_refused_when_the_claim_is_submitted(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->submitClaim($this->createClaim([$student->id])['id']);

        $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.$claim['id'].'/lines', ['student_ids' => [$student->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => GovernmentClaimController::NOT_DRAFT_MESSAGE]);
    }

    public function test_submit_sets_the_submit_fields_and_the_action_flags(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->createClaim([$student->id]);

        $submitted = $this->submitClaim($claim['id']);

        $this->assertSame('submitted', $submitted['status']);
        $this->assertNotNull($submitted['submitted_at']);
        $this->assertSame($submitted['submitted_by']['id'], GovernmentClaim::firstOrFail()->submitted_by);
        $this->assertSame([false, false, false, true, true], [$submitted['can_edit_lines'], $submitted['can_submit'], $submitted['can_cancel'], $submitted['can_record_collection'], $submitted['can_disallow_lines']]);
        $this->assertSame([false, false], [$submitted['lines'][0]['can_undo_disallowance'], ! $submitted['lines'][0]['can_disallow']]);
    }

    public function test_submit_or_cancel_a_submitted_claim_is_refused(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->submitClaim($this->createClaim([$student->id])['id']);

        foreach (['submit', 'cancel'] as $action) {
            $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.$claim['id'].'/'.$action)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['status' => GovernmentClaimController::NOT_DRAFT_MESSAGE]);
        }

        $this->assertSame('submitted', GovernmentClaim::firstOrFail()->status);
    }

    public function test_cancel_a_draft_claim_frees_its_students(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->createClaim([$student->id]);

        $cancelled = $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.$claim['id'].'/cancel')->assertOk()->json('government_claim');

        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertNotNull($cancelled['cancelled_at']);
        $this->assertSame($cancelled['cancelled_by']['id'], GovernmentClaim::firstOrFail()->cancelled_by);
        $this->postClaim([$student->id])->assertCreated()->assertJsonPath('government_claim.claim_number', 'GC-000002');
    }

    public function test_reassessment_flags_the_line_changed_after_claim(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->submitClaim($this->createClaim([$student->id])['id']);
        $claimedAssessmentId = $claim['lines'][0]['assessment_id'];
        $this->escType->forceFill(['value' => self::REVISED_VALUE])->save();

        $this->postReassess($claimedAssessmentId, $this->cashPlan)->assertCreated();

        $detail = $this->fetchClaim($claim['id'])->assertOk()->json('government_claim');
        $line = $detail['lines'][0];
        $this->assertSame([self::ESC_VALUE, self::REVISED_VALUE, true, $claimedAssessmentId], [$line['claimed_amount'], $line['current_amount'], $line['is_changed_after_claim'], $line['assessment_id']]);
        $this->assertNotSame($claimedAssessmentId, $line['current_assessment_id']);
        $this->assertTrue($detail['has_changed_lines']);
        $this->assertSame(['submitted', '9000.00'], [$detail['status'], $detail['claimed_total']]);
    }

    public function test_reassessment_with_the_same_amount_is_not_flagged(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->submitClaim($this->createClaim([$student->id])['id']);

        $this->postReassess($claim['lines'][0]['assessment_id'], $this->cashPlan)->assertCreated();

        $detail = $this->fetchClaim($claim['id'])->assertOk()->json('government_claim');
        $this->assertNotSame($detail['lines'][0]['assessment_id'], $detail['lines'][0]['current_assessment_id']);
        $this->assertFalse($detail['lines'][0]['is_changed_after_claim']);
        $this->assertFalse($detail['has_changed_lines']);
    }

    public function test_list_filters_search_and_row_keys(): void
    {
        $first = $this->createClaim([$this->assessGrantee($this->escType)->id]);
        $voucherType = DiscountType::factory()->government()->create(['name' => 'SHS Voucher', 'value' => '5000.00', 'stages' => $this->escType->stages]);
        $secondStudent = $this->assessGrantee($voucherType);
        $second = $this->postClaim([$secondStudent->id], ['discount_type_id' => $voucherType->id, 'reference_no' => 'VCH-77'])->assertCreated()->json('government_claim');
        $this->submitClaim($second['id']);

        $all = $this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL)->assertOk();
        $this->assertSame(['government_claims', 'meta'], array_keys($all->json()));
        $this->assertSame(self::CLAIM_ROW_KEYS, array_keys($all->json('government_claims.0')));
        $this->assertSame([$second['id'], $first['id']], array_column($all->json('government_claims'), 'id'));
        $this->assertSame(['current_page', 'last_page', 'per_page', 'total'], array_keys($all->json('meta')));

        $this->assertSame([$second['id']], array_column($this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL.'?status=submitted')->json('government_claims'), 'id'));
        $this->assertSame([$first['id']], array_column($this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL.'?discount_type_id='.$this->escType->id)->json('government_claims'), 'id'));
        $this->assertSame([$second['id']], array_column($this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL.'?search=vch-77')->json('government_claims'), 'id'));
        $this->assertSame([$first['id']], array_column($this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL.'?search=gc-000001')->json('government_claims'), 'id'));
        $this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_show_returns_404_for_an_unknown_claim(): void
    {
        $this->fetchClaim(self::MISSING_ID)->assertNotFound();
        $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.self::MISSING_ID.'/submit')->assertNotFound();
        $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.self::MISSING_ID.'/lines', ['student_ids' => [$this->createEnrolledStudent('JHS')->id]])->assertNotFound();
    }

    public function test_claims_post_nothing(): void
    {
        $student = $this->assessGrantee($this->escType);
        $entryCount = JournalEntry::count();

        $claim = $this->createClaim([$student->id]);
        $this->submitClaim($claim['id']);

        $this->assertSame($entryCount, JournalEntry::count());
    }
}
