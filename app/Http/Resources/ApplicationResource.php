<?php

namespace App\Http\Resources;

use App\Models\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Application
 */
class ApplicationResource extends JsonResource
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
            'job_opening' => [
                'id' => $this->jobOpening->id,
                'position' => $this->jobOpening->position ? ['id' => $this->jobOpening->position->id, 'title' => $this->jobOpening->position->title] : null,
                'status' => $this->jobOpening->status,
                'requires_demo_teaching' => $this->jobOpening->requires_demo_teaching,
            ],
            'applicant' => [
                'id' => $this->applicant->id,
                'last_name' => $this->applicant->last_name,
                'first_name' => $this->applicant->first_name,
                'email' => $this->applicant->email,
                'purged_at' => $this->applicant->purged_at,
            ],
            'stage' => $this->stage,
            'allowed_stages' => $this->listAllowedStages(),
            'hired_employee' => $this->hiredEmployee ? ['id' => $this->hiredEmployee->id, 'employee_no' => $this->hiredEmployee->employee_no] : null,
            'stage_events' => ApplicationStageEventResource::collection($this->stageEvents),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
