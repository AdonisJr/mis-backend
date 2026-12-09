<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGovernmentCollectionRequest;
use App\Http\Requests\VoidGovernmentCollectionRequest;
use App\Http\Resources\GovernmentClaimResource;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Support\BillingPosting;
use App\Support\GovernmentCollectionAllocator;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class GovernmentCollectionController extends Controller
{
    public const NOT_SUBMITTED_MESSAGE = 'Collections can be recorded only on a submitted claim.';

    public const OVER_CAP_MESSAGE_FORMAT = "The amount exceeds the claim's open amount of %s.";

    public const AMOUNT_MISMATCH_MESSAGE_FORMAT = "The amount must equal the selected lines' total of %s.";

    public const LINE_NOT_OPEN_MESSAGE = 'The line is not an open line of this claim.';

    public const DATE_BEFORE_SUBMIT_MESSAGE = 'The collection date cannot be before the claim was submitted.';

    public const ALREADY_VOIDED_MESSAGE = 'The collection is already voided.';

    private const MONEY_SCALE = 2;

    public function createCollection(StoreGovernmentCollectionRequest $request, int $id): JsonResponse
    {
        GovernmentClaim::findOrFail($id);
        $claim = DB::transaction(fn () => $this->createWithinLock($request, $id), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())], Response::HTTP_CREATED);
    }

    public function voidCollection(VoidGovernmentCollectionRequest $request, int $id): JsonResponse
    {
        $storedCollection = GovernmentCollection::findOrFail($id);
        $claim = DB::transaction(fn () => $this->voidWithinLock($request, $storedCollection), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())]);
    }

    private function createWithinLock(StoreGovernmentCollectionRequest $request, int $claimId): GovernmentClaim
    {
        $claim = GovernmentClaim::lockForWrite($claimId);
        $claim->setRelation('lines', $claim->lines()->lockForUpdate()->get());

        if (! $claim->isSubmitted()) {
            throw ValidationException::withMessages(['status' => self::NOT_SUBMITTED_MESSAGE]);
        }

        $lineIds = collect($request->validated('line_ids'))->map(fn ($lineId) => (int) $lineId);
        $amount = BigDecimal::of((string) $request->validated('amount'))->toScale(self::MONEY_SCALE);
        $pickedLines = (new GovernmentCollectionAllocator($claim))->pickLines($lineIds, $amount);
        $this->guardDate($request, $claim);

        $collection = new GovernmentCollection($request->safe()->only(['reference_no', 'remarks']));
        $collection->forceFill([
            'government_claim_id' => $claim->id,
            'collection_date' => $request->validated('collection_date'),
            'amount' => (string) $amount,
            'bank_account_id' => (int) $request->validated('bank_account_id'),
            'recorded_by' => $request->user()->id,
        ])->save();

        foreach ($pickedLines as $line) {
            $collection->lines()->attach($line->id, ['amount' => $line->claimed_amount]);
            $line->forceFill(['status' => GovernmentClaimLine::STATUS_PAID])->save();
        }

        $claim->refreshSettledStatus();
        $collection->load(GovernmentCollection::ROW_RELATIONS)->setRelation('claim', $claim);
        (new BillingPosting($request->user()))->postCollection($collection);

        return $claim;
    }

    private function guardDate(StoreGovernmentCollectionRequest $request, GovernmentClaim $claim): void
    {
        if ($request->validated('collection_date') < $claim->submitted_at->toDateString()) {
            throw ValidationException::withMessages(['collection_date' => self::DATE_BEFORE_SUBMIT_MESSAGE]);
        }
    }

    private function voidWithinLock(VoidGovernmentCollectionRequest $request, GovernmentCollection $storedCollection): GovernmentClaim
    {
        $claim = GovernmentClaim::lockForWrite($storedCollection->government_claim_id);
        // re-read under the lock: a second tab may have voided this row meanwhile
        $collection = GovernmentCollection::lockForUpdate()->findOrFail($storedCollection->id);

        if ($collection->isVoided()) {
            throw ValidationException::withMessages(['government_collection' => self::ALREADY_VOIDED_MESSAGE]);
        }

        $collection->forceFill([
            'voided_at' => now(),
            'voided_by' => $request->user()->id,
            'void_reason' => $request->validated('void_reason'),
        ])->save();

        foreach ($collection->lines()->orderBy('government_claim_lines.id')->lockForUpdate()->get() as $line) {
            $line->forceFill(['status' => GovernmentClaimLine::STATUS_OPEN])->save();
        }

        $claim->refreshSettledStatus();
        $collection->load(GovernmentCollection::ROW_RELATIONS)->setRelation('claim', $claim);
        (new BillingPosting($request->user()))->reverseCollection($collection);

        return $claim;
    }
}
