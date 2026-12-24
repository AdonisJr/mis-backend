<?php

namespace App\Http\Controllers;

use App\Http\Requests\HireApplicationRequest;
use App\Http\Resources\ApplicationResource;
use App\Models\Application;
use App\Support\ApplicantHirer;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ApplicationHireController extends Controller
{
    public function hireApplication(HireApplicationRequest $request, int $id): JsonResponse
    {
        $application = Application::with('applicant')->findOrFail($id);
        [$hiredApplication, $employee] = (new ApplicantHirer($request))->hire($application);

        return response()->json([
            'application' => ApplicationResource::make($hiredApplication->load(ApplicationController::DETAIL_RELATIONS)),
            'employee' => $employee->only(['id', 'employee_no', 'last_name', 'first_name']),
        ], Response::HTTP_CREATED);
    }
}
