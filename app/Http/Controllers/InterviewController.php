<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveInterviewRequest;
use App\Http\Resources\InterviewResource;
use App\Models\Application;
use App\Models\Employee;
use App\Models\Interview;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class InterviewController extends Controller
{
    public function listInterviews(int $id): JsonResponse
    {
        $interviews = Application::findOrFail($id)->interviews()->orderBy('scheduled_at')->orderBy('id')->get();

        return response()->json(['interviews' => InterviewResource::collection($interviews)]);
    }

    public function createInterview(SaveInterviewRequest $request, int $id): JsonResponse
    {
        Application::findOrFail($id);
        $interview = DB::transaction(function () use ($request, $id) {
            return $this->lockOpenApplication($id)->interviews()->create($request->validated());
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['interview' => InterviewResource::make($interview)], Response::HTTP_CREATED);
    }

    public function updateInterview(SaveInterviewRequest $request, int $id): JsonResponse
    {
        $interview = Interview::findOrFail($id);
        DB::transaction(function () use ($request, $interview) {
            $this->lockOpenApplication($interview->application_id);
            $interview->fill($request->validated())->save();
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['interview' => InterviewResource::make($interview)]);
    }

    public function deleteInterview(int $id): Response
    {
        $interview = Interview::findOrFail($id);
        DB::transaction(function () use ($interview) {
            $this->lockOpenApplication($interview->application_id);
            $interview->delete();
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    // a hired, rejected or withdrawn application keeps its interviews as they were
    private function lockOpenApplication(int $applicationId): Application
    {
        $application = Application::lockForUpdate()->findOrFail($applicationId);

        if (! $application->isOpen()) {
            throw ValidationException::withMessages(['application' => Application::CLOSED_MESSAGE]);
        }

        return $application;
    }
}
