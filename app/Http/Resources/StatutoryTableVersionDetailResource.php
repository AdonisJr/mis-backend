<?php

namespace App\Http\Resources;

use App\Models\StatutoryTableVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StatutoryTableVersion
 */
class StatutoryTableVersionDetailResource extends StatutoryTableVersionResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'rows' => $this->buildRowCollection(),
        ];
    }

    private function buildRowCollection(): AnonymousResourceCollection
    {
        /** @var class-string<JsonResource> $rowResource */
        $rowResource = match ($this->agency) {
            StatutoryTableVersion::AGENCY_SSS => SssContributionBracketResource::class,
            StatutoryTableVersion::AGENCY_PHILHEALTH => PhilHealthPremiumRateResource::class,
            StatutoryTableVersion::AGENCY_PAGIBIG => PagIbigContributionRateResource::class,
            default => WithholdingTaxBracketResource::class,
        };

        return $rowResource::collection($this->listRows());
    }
}
