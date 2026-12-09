<?php

namespace App\Support;

use App\Models\Assessment;
use App\Models\AssessmentDiscount;
use App\Models\DiscountType;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\Student;
use App\Models\StudentDiscount;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Who can be claimed for one school year and government type, and what each student's current subsidy is. */
class GovernmentClaimEligibility
{
    public function __construct(private readonly int $schoolYearId, private readonly int $discountTypeId) {}

    /**
     * @return Collection<int, array{student: Student, assessment_id: int, government_amount: string, reference_no: string|null}>
     */
    public function listEligibleRows(?int $exceptClaimId = null): Collection
    {
        $heldStudentIds = StudentDiscount::query()
            ->where('school_year_id', $this->schoolYearId)
            ->where('discount_type_id', $this->discountTypeId)
            ->select('student_id');
        $students = Student::query()
            ->whereIn('id', $heldStudentIds)
            ->whereNotIn('id', $this->buildClaimedStudentQuery($exceptClaimId))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
        $currentByStudent = $this->buildCurrentByStudent($students->pluck('id'));

        return $students
            ->map(fn (Student $student) => $this->buildRow($student, $currentByStudent->get($student->id)))
            ->filter()
            ->values();
    }

    /**
     * @param  Collection<int, int>  $studentIds
     * @return Collection<int, array{assessment_id: int, amount: string, reference_no: string|null}>
     */
    public function buildCurrentByStudent(Collection $studentIds): Collection
    {
        return Assessment::query()
            ->current()
            ->where('assessments.school_year_id', $this->schoolYearId)
            ->whereIn('assessments.student_id', $studentIds)
            ->with('discounts')
            ->get()
            ->mapWithKeys(fn (Assessment $assessment) => [$assessment->student_id => [
                'assessment_id' => $assessment->id,
                'amount' => AccountBalanceCalculator::formatAmount(self::sumGovernmentAmount($assessment)),
                'reference_no' => self::findGovernmentReference($assessment),
            ]]);
    }

    public static function assignCurrentAmounts(GovernmentClaim $claim): void
    {
        $eligibility = new self($claim->school_year_id, $claim->discount_type_id);
        $currentByStudent = $eligibility->buildCurrentByStudent($claim->lines->pluck('student_id'));

        foreach ($claim->lines as $line) {
            $current = $currentByStudent->get($line->student_id);
            $line->assignCurrentAmount($current['assessment_id'] ?? null, $current['amount'] ?? '0.00');
        }
    }

    /** The same sum BillingEntryBuilder debits to Receivable - Government. */
    public static function sumGovernmentAmount(Assessment $assessment): BigDecimal
    {
        return PaymentAllocation::sumAmounts(self::filterGovernmentDiscounts($assessment)->pluck('applied_amount'));
    }

    public static function findGovernmentReference(Assessment $assessment): ?string
    {
        return self::filterGovernmentDiscounts($assessment)->first()?->reference_no;
    }

    /** @return Collection<int, AssessmentDiscount> */
    private static function filterGovernmentDiscounts(Assessment $assessment): Collection
    {
        return $assessment->discounts->filter(fn (AssessmentDiscount $discount) => $discount->source === DiscountType::SOURCE_GOVERNMENT)->values();
    }

    /** @return Builder<GovernmentClaimLine> */
    private function buildClaimedStudentQuery(?int $exceptClaimId): Builder
    {
        return GovernmentClaimLine::query()
            ->select('student_id')
            ->whereHas('claim', fn (Builder $claimQuery) => $claimQuery
                ->where('school_year_id', $this->schoolYearId)
                ->where('discount_type_id', $this->discountTypeId)
                ->whereIn('status', GovernmentClaim::ACTIVE_STATUSES)
                ->when($exceptClaimId !== null, fn (Builder $query) => $query->whereKeyNot($exceptClaimId)));
    }

    /**
     * @param  array{assessment_id: int, amount: string, reference_no: string|null}|null  $current
     * @return array{student: Student, assessment_id: int, government_amount: string, reference_no: string|null}|null
     */
    private function buildRow(Student $student, ?array $current): ?array
    {
        if ($current === null || ! BigDecimal::of($current['amount'])->isPositive()) {
            return null;
        }

        return [
            'student' => $student,
            'assessment_id' => $current['assessment_id'],
            'government_amount' => $current['amount'],
            'reference_no' => $current['reference_no'],
        ];
    }
}
