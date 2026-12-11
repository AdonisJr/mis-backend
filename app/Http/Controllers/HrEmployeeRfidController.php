<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateEmployeeRfidRequest;
use App\Http\Resources\HrEmployeeRowResource;
use App\Models\Employee;
use App\Support\RfidCardRegistry;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class HrEmployeeRfidController extends Controller
{
    private const RELATIONS = ['department', 'position', 'user'];

    public function updateEmployeeRfid(UpdateEmployeeRfidRequest $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);

        if ($employee->isSeparated()) {
            return response()->json(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        (new RfidCardRegistry($request->validated('rfid')))->assignTo($employee);

        return $this->buildEmployeeResponse($employee);
    }

    public function deleteEmployeeRfid(int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $employee->forceFill(['rfid' => null])->save();

        return $this->buildEmployeeResponse($employee);
    }

    private function buildEmployeeResponse(Employee $employee): JsonResponse
    {
        return response()->json(['employee' => HrEmployeeRowResource::make($employee->load(self::RELATIONS))]);
    }
}
