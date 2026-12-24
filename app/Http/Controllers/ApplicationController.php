<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListOpeningApplicationsRequest;
use App\Http\Requests\MoveApplicationStageRequest;
use App\Http\Requests\StoreApplicationRequest;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\ApplicationRowResource;
use App\Models\Applicant;
use App\Models\Application;
use App\Models\ApplicationStageEvent;
use App\Models\Employee;
use App\Models\JobOpening;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ApplicationController extends Controller
{
    public const DETAIL_RELATIONS = ['applicant', 'jobOpening.position', 'hiredEmployee', 'stageEvents.user'];

    private const BOARD_RELATIONS = ['applicant', 'hiredEmployee'];

    public function listOpeningApplications(ListOpeningApplicationsRequest $request, int $id): JsonResponse
    {
        $opening = JobOpening::findOrFail($id);
        $boardApplications = $opening->applications()->with(self::BOARD_RELATIONS)
            ->when($request->filled('stage'), fn ($query) => $query->where('stage', $request->validated('stage')))
            ->orderBy('id')
            ->get();
        // the shared opening keeps allowed_stages free of a query per row
        $boardApplications->each(fn (Application $application) => $application->setRelation('jobOpening', $opening));

        return response()->json(['applications' => ApplicationRowResource::collection($boardApplications)]);
    }

    public function listApplicantApplications(int $id): JsonResponse
    {
        $applicant = Applicant::findOrFail($id);
        $applicantApplications = $applicant->applications()->with(self::DETAIL_RELATIONS)->orderByDesc('id')->get();

        return response()->json(['applications' => ApplicationResource::collection($applicantApplications)]);
    }

    public function createApplication(StoreApplicationRequest $request, int $id): JsonResponse
    {
        Applicant::findOrFail($id);
        $application = DB::transaction(fn () => $this->createWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['application' => ApplicationResource::make($application->load(self::DETAIL_RELATIONS))], Response::HTTP_CREATED);
    }

    public function moveStage(MoveApplicationStageRequest $request, int $id): JsonResponse
    {
        Application::findOrFail($id);
        $application = DB::transaction(fn () => $this->moveWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['application' => ApplicationResource::make($application->load(self::DETAIL_RELATIONS))]);
    }

    private function createWithinLock(StoreApplicationRequest $request, int $applicantId): Application
    {
        $applicant = Applicant::lockForUpdate()->findOrFail($applicantId);

        if ($applicant->isPurged()) {
            throw ValidationException::withMessages(['applicant' => Applicant::PURGED_MESSAGE]);
        }

        $jobOpeningId = (int) $request->validated('job_opening_id');
        $this->rejectUnusableOpening($applicant, $jobOpeningId);
        $application = $applicant->applications()->create(['job_opening_id' => $jobOpeningId]);
        $application->stageEvents()->create(['user_id' => $request->user()->id, 'from_stage' => null, 'to_stage' => Application::STAGE_APPLIED]);

        return $application;
    }

    // re-checked under the applicant lock, because the opening can close or a second request can apply first
    private function rejectUnusableOpening(Applicant $applicant, int $jobOpeningId): void
    {
        if (! JobOpening::lockForUpdate()->findOrFail($jobOpeningId)->isOpen()) {
            throw ValidationException::withMessages(['job_opening_id' => Application::OPENING_NOT_OPEN_MESSAGE]);
        }

        if ($applicant->applications()->where('job_opening_id', $jobOpeningId)->exists()) {
            throw ValidationException::withMessages(['job_opening_id' => Application::DUPLICATE_MESSAGE]);
        }
    }

    private function moveWithinLock(MoveApplicationStageRequest $request, int $id): Application
    {
        $application = Application::lockForUpdate()->with('jobOpening')->findOrFail($id);
        $targetStage = $request->validated('stage');

        if (! $application->canMoveTo($targetStage)) {
            throw ValidationException::withMessages(['stage' => sprintf(Application::INVALID_TRANSITION_MESSAGE, $application->stage, $targetStage)]);
        }

        $application->changeStage(new ApplicationStageEvent([
            'user_id' => $request->user()->id,
            'to_stage' => $targetStage,
            'note' => $request->validated('note'),
        ]));

        return $application;
    }
}
