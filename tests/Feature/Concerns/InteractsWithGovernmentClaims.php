<?php

namespace Tests\Feature\Concerns;

use App\Models\DiscountType;
use App\Models\FeeItem;
use App\Models\GradeLevel;
use App\Models\JournalEntry;
use App\Models\PaymentPlan;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

trait InteractsWithGovernmentClaims
{
    use InteractsWithBillingPosting;

    private const CLAIMS_URL = '/api/mis/government-claims';

    private const COLLECTIONS_URL = '/api/mis/government-collections';

    private const CLAIM_LINES_URL = '/api/mis/government-claim-lines';

    private const REPORT_URL = '/api/mis/reports/government-receivables';

    private const CLAIM_KEYS = [
        'id', 'claim_number', 'school_year', 'program', 'claim_date', 'reference_no', 'remarks', 'status', 'line_count', 'claimed_total', 'collected_total', 'disallowed_total',
        'open_total', 'has_changed_lines', 'lines', 'collections', 'created_by', 'created_at', 'submitted_at', 'submitted_by', 'settled_at', 'cancelled_at', 'cancelled_by',
        'can_edit_lines', 'can_submit', 'can_cancel', 'can_record_collection', 'can_disallow_lines',
    ];

    private const CLAIM_ROW_KEYS = [
        'id', 'claim_number', 'school_year', 'program', 'claim_date', 'reference_no', 'status', 'line_count', 'claimed_total', 'collected_total', 'disallowed_total',
        'open_total', 'submitted_at', 'created_at',
    ];

    private const LINE_KEYS = [
        'id', 'student', 'assessment_id', 'current_assessment_id', 'reference_no', 'claimed_amount', 'current_amount', 'is_changed_after_claim', 'status', 'disallow_reason',
        'disallowed_at', 'disallowed_by', 'disallow_undo_reason', 'can_disallow', 'can_undo_disallowance',
    ];

    private const COLLECTION_KEYS = [
        'id', 'collection_date', 'amount', 'reference_no', 'bank_account', 'remarks', 'lines', 'status', 'recorded_by', 'created_at', 'voided_at', 'voided_by', 'void_reason', 'can_void',
    ];

    private const REPORT_ROW_KEYS = [
        'school_year', 'program', 'assessed_total', 'claimed_total', 'collected_total', 'disallowed_total', 'unclaimed_total', 'open_total', 'claim_difference_total', 'outstanding_total',
    ];

    private const ESC_VALUE = '9000.00';

    private const REVISED_VALUE = '7500.00';

    private const TUITION = '20000.00';

    private const CLAIM_DATE = '2030-07-15';

    private DiscountType $escType;

    private PaymentPlan $cashPlan;

    private function setUpGovernmentFixtures(): void
    {
        $this->setUpAssessmentFixtures();
        $this->travelTo(CarbonImmutable::parse(self::CLAIM_DATE.' 10:00:00', self::MANILA));
        $this->createJhsSchedule([[$this->createFeeItem(self::TUITION_FEE, FeeItem::CATEGORY_TUITION), self::TUITION]]);
        $this->cashPlan = $this->createCashPlan();
        $this->escType = DiscountType::factory()->government()->create(['name' => 'ESC Grant', 'value' => self::ESC_VALUE]);
    }

    private function assessGrantee(DiscountType $discountType): Student
    {
        $student = $this->createEnrolledStudent(GradeLevel::STAGE_JHS);
        $this->assignType($student, $discountType);
        $this->assessStudent($student, $this->cashPlan);

        return $student;
    }

    /**
     * @param  list<int>  $studentIds
     * @param  array<string, mixed>  $fields
     */
    private function postClaim(array $studentIds, array $fields = []): TestResponse
    {
        return $this->sendAs($this->adminToken, 'POST', self::CLAIMS_URL, [
            'school_year_id' => $this->schoolYear->id,
            'discount_type_id' => $this->escType->id,
            'claim_date' => self::CLAIM_DATE,
            'student_ids' => $studentIds,
            ...$fields,
        ]);
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<string, mixed>
     */
    private function createClaim(array $studentIds): array
    {
        return $this->postClaim($studentIds)->assertCreated()->json('government_claim');
    }

    /** @return array<string, mixed> */
    private function submitClaim(int $claimId): array
    {
        return $this->sendAs($this->adminToken, 'PUT', self::CLAIMS_URL.'/'.$claimId.'/submit')->assertOk()->json('government_claim');
    }

    /** @return array<string, mixed> */
    private function createSubmittedClaim(int $studentCount = 2): array
    {
        $studentIds = array_map(fn () => $this->assessGrantee($this->escType)->id, range(1, $studentCount));

        return $this->submitClaim($this->createClaim($studentIds)['id']);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function recordCollection(int $claimId, array $fields): TestResponse
    {
        return $this->sendAs($this->adminToken, 'POST', self::CLAIMS_URL.'/'.$claimId.'/collections', [
            'collection_date' => self::CLAIM_DATE,
            'reference_no' => 'LBP-0001',
            ...$fields,
        ]);
    }

    private function voidCollection(int $collectionId, string $reason = 'Wrong remittance'): TestResponse
    {
        return $this->sendAs($this->adminToken, 'PUT', self::COLLECTIONS_URL.'/'.$collectionId.'/void', ['void_reason' => $reason]);
    }

    private function disallowLine(int $lineId, string $reason = 'Not enrolled'): TestResponse
    {
        return $this->sendAs($this->adminToken, 'PUT', self::CLAIM_LINES_URL.'/'.$lineId.'/disallow', ['reason' => $reason]);
    }

    private function undoDisallowance(int $lineId, string $reason = 'Resolved'): TestResponse
    {
        return $this->sendAs($this->adminToken, 'PUT', self::CLAIM_LINES_URL.'/'.$lineId.'/undo-disallowance', ['reason' => $reason]);
    }

    private function fetchClaim(int $claimId): TestResponse
    {
        return $this->sendAs($this->adminToken, 'GET', self::CLAIMS_URL.'/'.$claimId);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function fetchReport(array $query = []): TestResponse
    {
        return $this->sendAs($this->adminToken, 'GET', self::REPORT_URL.'?'.http_build_query($query));
    }

    private function findSourceEntry(string $sourceType, int $sourceId): ?JournalEntry
    {
        return JournalEntry::where('source_type', $sourceType)->where('source_id', $sourceId)->whereNull('reversal_of_id')->first();
    }
}
