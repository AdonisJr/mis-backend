<?php

namespace App\Http\Resources;

use App\Models\PreviousEmployerIncome;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PreviousEmployerIncome
 */
class PreviousEmployerIncomeResource extends JsonResource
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
            'employee_id' => $this->employee_id,
            'year' => $this->year,
            'employer_name' => $this->employer_name,
            'employer_tin' => $this->employer_tin,
            'taxable_compensation' => $this->taxable_compensation,
            'non_taxable_compensation' => $this->non_taxable_compensation,
            'tax_withheld' => $this->tax_withheld,
            'created_by' => PayrollRunResource::describePerson($this->creator),
            'updated_by' => PayrollRunResource::describePerson($this->updater),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
