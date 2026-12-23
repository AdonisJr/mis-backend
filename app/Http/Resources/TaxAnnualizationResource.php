<?php

namespace App\Http\Resources;

use App\Models\TaxAnnualization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaxAnnualization
 */
class TaxAnnualizationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee' => $this->employee->describeBrief(),
            'year' => $this->year,
            ...$this->only(TaxAnnualization::FIGURE_ATTRIBUTES),
            'payroll_run' => ['id' => $this->run->id, 'run_number' => $this->run->run_number],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
