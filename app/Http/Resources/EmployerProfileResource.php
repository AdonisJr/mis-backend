<?php

namespace App\Http\Resources;

use App\Models\EmployerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployerProfile
 */
class EmployerProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...$this->only(EmployerProfile::HEADER_FIELDS),
            'is_complete' => $this->isComplete(),
            'updated_by' => PayrollRunResource::describePerson($this->updater),
            'updated_at' => $this->updated_at,
        ];
    }
}
