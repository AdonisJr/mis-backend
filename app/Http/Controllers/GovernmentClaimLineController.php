<?php

namespace App\Http\Controllers;

use App\Http\Requests\DisallowGovernmentClaimLineRequest;
use App\Http\Requests\UndoGovernmentDisallowanceRequest;
use App\Http\Resources\GovernmentClaimResource;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Support\BillingPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GovernmentClaimLineController extends Controller
{
    public const NOT_DISALLOWABLE_MESSAGE = 'Only an open line of a submitted claim can be disallowed.';

    public const NOT_DISALLOWED_MESSAGE = 'Only a disallowed line can be undone.';

    public function disallowLine(DisallowGovernmentClaimLineRequest $request, int $id): JsonResponse
    {
        $storedLine = GovernmentClaimLine::findOrFail($id);
        $claim = DB::transaction(fn () => $this->disallowWithinLock($request, $storedLine), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())]);
    }

    public function undoDisallowance(UndoGovernmentDisallowanceRequest $request, int $id): JsonResponse
    {
        $storedLine = GovernmentClaimLine::findOrFail($id);
        $claim = DB::transaction(fn () => $this->undoWithinLock($request, $storedLine), GovernmentClaim::TRANSACTION_ATTEMPTS);

        return response()->json(['government_claim' => GovernmentClaimResource::make($claim->loadDetail())]);
    }

    private function disallowWithinLock(DisallowGovernmentClaimLineRequest $request, GovernmentClaimLine $storedLine): GovernmentClaim
    {
        $claim = GovernmentClaim::lockForWrite($storedLine->government_claim_id);
        // re-read under the lock: a second tab may have changed this line meanwhile
        $line = GovernmentClaimLine::lockForUpdate()->findOrFail($storedLine->id);

        if (! $claim->isSubmitted() || ! $line->isOpen()) {
            throw ValidationException::withMessages(['line' => self::NOT_DISALLOWABLE_MESSAGE]);
        }

        $line->forceFill([
            'status' => GovernmentClaimLine::STATUS_DISALLOWED,
            'disallow_reason' => $request->validated('reason'),
            'disallowed_at' => now(),
            'disallowed_by' => $request->user()->id,
            'disallow_undone_at' => null,
            'disallow_undone_by' => null,
            'disallow_undo_reason' => null,
        ])->save();
        $claim->refreshSettledStatus();
        $line->load('student')->setRelation('claim', $claim);
        (new BillingPosting($request->user()))->postDisallowance($line);

        return $claim;
    }

    private function undoWithinLock(UndoGovernmentDisallowanceRequest $request, GovernmentClaimLine $storedLine): GovernmentClaim
    {
        $claim = GovernmentClaim::lockForWrite($storedLine->government_claim_id);
        $line = GovernmentClaimLine::lockForUpdate()->findOrFail($storedLine->id);

        if (! $line->isDisallowed()) {
            throw ValidationException::withMessages(['line' => self::NOT_DISALLOWED_MESSAGE]);
        }

        $line->forceFill([
            'status' => GovernmentClaimLine::STATUS_OPEN,
            'disallow_undone_at' => now(),
            'disallow_undone_by' => $request->user()->id,
            'disallow_undo_reason' => $request->validated('reason'),
        ])->save();
        $claim->refreshSettledStatus();
        $line->load('student')->setRelation('claim', $claim);
        (new BillingPosting($request->user()))->reverseDisallowance($line);

        return $claim;
    }
}
