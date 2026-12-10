<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateStudentRequirementRequest;
use App\Http\Requests\UploadStudentRequirementFileRequest;
use App\Http\Resources\StudentRequirementResource;
use App\Models\RequirementType;
use App\Models\Student;
use App\Models\StudentRequirement;
use App\Support\ApplicableRequirementFinder;
use App\Support\StudentRequirementRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class StudentRequirementController extends Controller
{
    public const NOT_APPLICABLE_MESSAGE = 'The requirement does not apply to this student.';

    public const NO_FILE_MESSAGE = 'No file is attached to this requirement.';

    private const ITEM_RELATIONS = ['receivedBy', 'events.user'];

    private const DISPOSITION_HEADER = 'Content-Disposition';

    private const CONTROL_CHARACTERS = '/[\x00-\x1F\x7F]/';

    public function listRequirements(int $id): JsonResponse
    {
        $student = Student::findOrFail($id);
        $finder = new ApplicableRequirementFinder(collect([$student]));
        $itemRecords = StudentRequirement::where('student_id', $student->id)->with(self::ITEM_RELATIONS)->get()->keyBy('requirement_type_id');
        $items = $finder->listApplicableTypes($student)->map(fn (RequirementType $type) => $this->resolveItem($itemRecords->get($type->id), $type));

        return response()->json([
            'student' => [
                'id' => $student->id,
                'admission_type' => $student->admission_type,
                'grade_level' => $this->buildGradeLevelSummary($finder, $student),
            ],
            'requirements' => StudentRequirementResource::collection($items),
            'incomplete_requirements_count' => $finder->countIncomplete($student),
        ]);
    }

    public function updateRequirement(UpdateStudentRequirementRequest $request, int $id): JsonResponse
    {
        $student = Student::findOrFail($id);
        $requirementType = RequirementType::findOrFail((int) $request->route('typeId'));
        $record = (new StudentRequirementRecorder($student, $requirementType, $request->user()))->saveItem($request->validated());

        return $this->buildItemResponse($student, $requirementType, $record);
    }

    public function uploadRequirementFile(UploadStudentRequirementFileRequest $request, int $id): JsonResponse
    {
        $student = Student::findOrFail($id);
        $requirementType = RequirementType::findOrFail((int) $request->route('typeId'));
        $record = (new StudentRequirementRecorder($student, $requirementType, $request->user()))->replaceFile($request->file('file'));

        return $this->buildItemResponse($student, $requirementType, $record);
    }

    public function deleteRequirementFile(Request $request, int $id, int $typeId): JsonResponse
    {
        $student = Student::find($id);
        $requirementType = RequirementType::find($typeId);
        $record = $student && $requirementType ? (new StudentRequirementRecorder($student, $requirementType, $request->user()))->removeFile() : null;

        if ($record === null) {
            return $this->buildNoFileResponse();
        }

        return $this->buildItemResponse($student, $requirementType, $record);
    }

    public function showRequirementFile(int $id, int $typeId): Response|JsonResponse
    {
        $record = StudentRequirement::where('student_id', $id)->where('requirement_type_id', $typeId)->first();
        $fileDisk = Storage::disk(StudentRequirementRecorder::FILE_DISK);

        if ($record?->file_path === null || ! $fileDisk->exists($record->file_path)) {
            return $this->buildNoFileResponse();
        }

        return $fileDisk->response($record->file_path, $record->file_name, ['Content-Type' => $record->file_mime, self::DISPOSITION_HEADER => $this->buildDispositionHeader($record->file_name)]);
    }

    private function buildItemResponse(Student $student, RequirementType $requirementType, ?StudentRequirement $record): JsonResponse
    {
        if ($record === null) {
            return response()->json(['message' => self::NOT_APPLICABLE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $finder = new ApplicableRequirementFinder(collect([$student]));
        $loadedRecord = $record->exists ? $record->load(self::ITEM_RELATIONS) : $record;

        return response()->json([
            'requirement' => StudentRequirementResource::make($this->resolveItem($loadedRecord, $requirementType)),
            'incomplete_requirements_count' => $finder->countIncomplete($student),
        ]);
    }

    private function buildNoFileResponse(): JsonResponse
    {
        return response()->json(['message' => self::NO_FILE_MESSAGE], Response::HTTP_NOT_FOUND);
    }

    /**
     * @return array{id: int, name: string, stage: string}|null
     */
    private function buildGradeLevelSummary(ApplicableRequirementFinder $finder, Student $student): ?array
    {
        $gradeLevel = $finder->findGradeLevel($student);

        return $gradeLevel ? ['id' => $gradeLevel->id, 'name' => $gradeLevel->name, 'stage' => $gradeLevel->stage] : null;
    }

    private function resolveItem(?StudentRequirement $record, RequirementType $requirementType): StudentRequirement
    {
        // an item nobody has touched has no row yet, so an unsaved record stands in for it
        return ($record ?? new StudentRequirement)->setRelation('requirementType', $requirementType);
    }

    private function buildDispositionHeader(string $fileName): string
    {
        $safeName = addcslashes(preg_replace(self::CONTROL_CHARACTERS, '', $fileName), '"\\');

        return 'inline; filename="'.$safeName.'"';
    }
}
