<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListEligibleGovernmentStudentsRequest;
use App\Http\Requests\ListGovernmentClaimsRequest;
use App\Http\Requests\StoreGovernmentClaimRequest;
use App\Http\Requests\UpdateGovernmentClaimLinesRequest;
use App\Http\Resources\GovernmentClaimResource;
use App\Http\Resources\GovernmentClaimRowResource;
use App\Models\DiscountType;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\Student;
use App\Support\AccountBalanceCalculator;
use App\Support\ClaimNumberAllocator;
use App\Support\GovernmentClaimEligibility;
use App\Support\PaymentAllocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class GovernmentClaimController extends Controller
{
    use SearchesPaginatedLists;

    public const NOT_DRAFT_MESSAGE = 'Only a draft claim can be changed, submitted or cancelled.';

    public const NOT_ELIGIBLE_MESSAGE = 'The student is not eligible for this claim.';

    private const SEARCH_COLUMNS = ['government_claims.claim_number', 'government_claims.reference_no'];

    private const STUDENT_SUMMARY_FIELDS = ['id', 'lrn', 'first_name', 'middle_name', 'last_name'];

    public function listPrograms(): JsonResponse
    {
        $programs = DiscountType::where('source', DiscountType::SOURCE_GOVERNMENT)->orderBy('name')->orderBy('id')->get();

        return response()->json([
            'government_programs' => $programs->map(fn (DiscountType $program) => $program->only(['id', 'name', 'is_active']))->values(),
        ]);
    }

    public function listEligibleStudents(ListEligibleGovernmentStudentsRequest $request): JsonResponse
    {
        $eligibleRows = (new GovernmentClaimEligibility($request->integer('school_year_id'), $request->integer('discount_type_id')))->listEligibleRows();

        return response()->json([
            'eligible_students' => $eligibleRows->map(fn (array $row) => [...$row, 'student' => $row['student']->only(self::STUDENT_SUMMARY_FIELDS)])->all(),
            'eligible_total' => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts($eligibleRows->pluck('government_amount'))),
        ]);
    }

    public function listClaims(ListGovernmentClaimsRequest $request): JsonResponse
    {
        $listQuery = GovernmentClaim::with(GovernmentClaim::ROW_RELATIONS)
            ->when($request->filled('school_year_id'), fn (Builder $query) => $query->where('government_claims.school_year_id', $request->validated('school_year_id')))
            ->when($request->filled('discount_type_id'), fn (Builder $query) => $query->where('government_claims.discount_type_id', $request->validated('discount_type_id')))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('government_claims.status', $request->validated('status')))
            ->orderByDesc('government_claims.claim_date')
            ->orderByDesc('government_claims.id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $claimPage = $listQuery->paginate();

        return response()->json([
            'government_claims' => GovernmentClaimRowResource::collection($claimPage->getCollection()),
            'meta' => $this->buildPageMeta($claimPage),
        ]);
    }

    public function showClaim(int $id): JsonResponse
    {
        return response()->json(['government_claim' => GovernmentClaimResource::make(GovernmentClaim::findOrFail($id)->loadDetail())]);
    }

    public function createClaim(StoreGovernmentClaimRequest $request): JsonResponse
    {
        $claim = DB::transaction(fn () => $this->createWithinLock($request), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())], Response::HTTP_CREATED);
    }

    public function updateClaimLines(UpdateGovernmentClaimLinesRequest $request, int $id): JsonResponse
    {
        $storedClaim = GovernmentClaim::findOrFail($id);
        $claim = DB::transaction(fn () => $this->updateLinesWithinLock($request, $storedClaim), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())]);
    }

    public function submitClaim(Request $request, int $id): JsonResponse
    {
        $storedClaim = GovernmentClaim::findOrFail($id);
        $claim = DB::transaction(fn () => $this->changeDraftStatus($storedClaim, [
            'status' => GovernmentClaim::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'submitted_by' => $request->user()->id,
        ]), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())]);
    }

    public function cancelClaim(Request $request, int $id): JsonResponse
    {
        $storedClaim = GovernmentClaim::findOrFail($id);
        $claim = DB::transaction(fn () => $this->changeDraftStatus($storedClaim, [
            'status' => GovernmentClaim::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $request->user()->id,
        ]), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreGovernmentClaimRequest $request): GovernmentClaim
    {
        // lock order: type row (serialises one active claim per student, year and type) -> claim -> lines -> counter
        $this->lockDiscountType($request->integer('discount_type_id'));
        $eligibleRows = (new GovernmentClaimEligibility($request->integer('school_year_id'), $request->integer('discount_type_id')))->listEligibleRows()->keyBy(fn (array $row) => $row['student']->id);
        $studentIds = collect($request->validated('student_ids'))->map(fn ($studentId) => (int) $studentId);
        $this->guardEligible($studentIds, $eligibleRows);

        $claim = new GovernmentClaim($request->safe()->only(['claim_date', 'reference_no', 'remarks']));
        $claim->forceFill([
            // allocated after every check so a refused claim never reaches the counter
            'claim_number' => ClaimNumberAllocator::allocateNext(),
            'school_year_id' => $request->integer('school_year_id'),
            'discount_type_id' => $request->integer('discount_type_id'),
            'status' => GovernmentClaim::STATUS_DRAFT,
            'created_by' => $request->user()->id,
        ])->save();
        $claim->lines()->createMany($this->buildLineRows($studentIds, $eligibleRows));

        return $claim;
    }

    private function updateLinesWithinLock(UpdateGovernmentClaimLinesRequest $request, GovernmentClaim $storedClaim): GovernmentClaim
    {
        $this->lockDiscountType($storedClaim->discount_type_id);
        $claim = GovernmentClaim::lockForWrite($storedClaim->id);

        if (! $claim->isDraft()) {
            throw ValidationException::withMessages(['status' => self::NOT_DRAFT_MESSAGE]);
        }

        $keptLines = $claim->lines()->lockForUpdate()->get();
        $studentIds = collect($request->validated('student_ids'))->map(fn ($studentId) => (int) $studentId);
        $addedIds = $studentIds->reject(fn (int $studentId) => $keptLines->contains('student_id', $studentId))->all();
        $eligibleRows = (new GovernmentClaimEligibility($claim->school_year_id, $claim->discount_type_id))->listEligibleRows($claim->id)->keyBy(fn (array $row) => $row['student']->id);
        $this->guardEligible($studentIds->filter(fn (int $studentId) => in_array($studentId, $addedIds, true)), $eligibleRows);

        $keptLines->reject(fn (GovernmentClaimLine $line) => $studentIds->contains($line->student_id))->each->delete();
        $claim->lines()->createMany($this->buildLineRows(collect($addedIds), $eligibleRows));

        return $claim;
    }

    /** @param  array<string, mixed>  $changes */
    private function changeDraftStatus(GovernmentClaim $storedClaim, array $changes): GovernmentClaim
    {
        $claim = GovernmentClaim::lockForWrite($storedClaim->id);

        if (! $claim->isDraft()) {
            throw ValidationException::withMessages(['status' => self::NOT_DRAFT_MESSAGE]);
        }

        $claim->forceFill($changes)->save();

        return $claim;
    }

    private function lockDiscountType(int $discountTypeId): void
    {
        DiscountType::whereKey($discountTypeId)->lockForUpdate()->first();
    }

    /**
     * @param  Collection<int, int>  $studentIds  keys keep the submitted positions
     * @param  Collection<int, array<string, mixed>>  $eligibleRows  keyed by student id
     */
    private function guardEligible(Collection $studentIds, Collection $eligibleRows): void
    {
        $messages = [];

        foreach ($studentIds as $position => $studentId) {
            if (! $eligibleRows->has($studentId)) {
                $messages['student_ids.'.$position] = self::NOT_ELIGIBLE_MESSAGE;
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @param  Collection<int, int>  $studentIds
     * @param  Collection<int, array<string, mixed>>  $eligibleRows  keyed by student id
     * @return list<array<string, mixed>>
     */
    private function buildLineRows(Collection $studentIds, Collection $eligibleRows): array
    {
        return $studentIds->values()->map(fn (int $studentId) => [
            'student_id' => $studentId,
            'assessment_id' => $eligibleRows->get($studentId)['assessment_id'],
            'claimed_amount' => $eligibleRows->get($studentId)['government_amount'],
            'reference_no' => $eligibleRows->get($studentId)['reference_no'],
        ])->all();
    }
}
