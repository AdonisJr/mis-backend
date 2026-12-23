<?php

namespace App\Http\Controllers;

use App\Http\Resources\CertificateOfEmploymentResource;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;

class CertificateOfEmploymentController extends Controller
{
    public function showCertificate(int $id): JsonResponse
    {
        $employee = Employee::with(['position', 'department'])->findOrFail($id);

        return response()->json(['certificate_of_employment' => CertificateOfEmploymentResource::make($employee)]);
    }
}
