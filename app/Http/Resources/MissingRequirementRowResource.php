<?php

namespace App\Http\Resources;

use App\Models\RequirementType;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Needs the relations periodEnrollment and pendingRequirementTypes that MissingRequirementsReportBuilder sets.
 *
 * @mixin Student
 */
class MissingRequirementRowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'student' => [
                'id' => $this->id,
                'lrn' => $this->lrn,
                'first_name' => $this->first_name,
                'middle_name' => $this->middle_name,
                'last_name' => $this->last_name,
                'admission_type' => $this->admission_type,
            ],
            'enrollment' => $this->buildEnrollmentSummary(),
            'pending_requirements' => $this->pendingRequirementTypes
                ->map(fn (RequirementType $type) => ['id' => $type->id, 'name' => $type->name, 'code' => $type->code])
                ->values(),
            'pending_count' => $this->pendingRequirementTypes->count(),
        ];
    }

    private function buildEnrollmentSummary(): ?array
    {
        $periodEnrollment = $this->periodEnrollment;

        if ($periodEnrollment === null) {
            return null;
        }

        return [
            'id' => $periodEnrollment->id,
            'section' => ['id' => $periodEnrollment->section->id, 'name' => $periodEnrollment->section->name],
            'grade_level' => ['id' => $periodEnrollment->section->gradeLevel->id, 'name' => $periodEnrollment->section->gradeLevel->name, 'stage' => $periodEnrollment->section->gradeLevel->stage],
            'term' => $periodEnrollment->term ? ['id' => $periodEnrollment->term->id, 'term_number' => $periodEnrollment->term->term_number, 'label' => $periodEnrollment->term->getLabel()] : null,
        ];
    }
}
