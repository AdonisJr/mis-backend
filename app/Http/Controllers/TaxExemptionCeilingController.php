<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaxExemptionCeilingRequest;
use App\Http\Resources\TaxExemptionCeilingResource;
use App\Models\TaxExemptionCeiling;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class TaxExemptionCeilingController extends Controller
{
    // a documented exception to pagination: the list holds one row per ceiling version
    public function listCeilings(): JsonResponse
    {
        $ceilings = TaxExemptionCeiling::with('creator')->orderByDesc('effective_from')->orderByDesc('id')->get();

        return response()->json(['tax_exemption_ceilings' => TaxExemptionCeilingResource::collection($ceilings)]);
    }

    public function createCeiling(StoreTaxExemptionCeilingRequest $request): JsonResponse
    {
        $ceiling = DB::transaction(fn () => $this->createWithinLock($request), TaxExemptionCeiling::TRANSACTION_ATTEMPTS);

        return response()->json(['tax_exemption_ceiling' => TaxExemptionCeilingResource::make($ceiling->load('creator'))], Response::HTTP_CREATED);
    }

    // the key's rows are locked, so two creates cannot both pass the later-date check
    private function createWithinLock(StoreTaxExemptionCeilingRequest $request): TaxExemptionCeiling
    {
        $key = $request->validated('key');
        TaxExemptionCeiling::where('key', $key)->lockForUpdate()->get(['id']);
        $latestDate = StoreTaxExemptionCeilingRequest::findLatestDate($key);

        if ($latestDate !== null && $request->validated('effective_from') <= $latestDate) {
            throw ValidationException::withMessages(['effective_from' => sprintf(StoreTaxExemptionCeilingRequest::NOT_LATER_MESSAGE, $latestDate)]);
        }

        $ceiling = new TaxExemptionCeiling($request->validated());
        $ceiling->forceFill(['created_by' => $request->user()->id])->save();

        return $ceiling;
    }
}
