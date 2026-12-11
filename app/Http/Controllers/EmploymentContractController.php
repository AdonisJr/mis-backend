<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListExpiringContractsRequest;
use App\Http\Requests\StoreEmploymentContractRequest;
use App\Http\Requests\UpdateEmploymentContractRequest;
use App\Http\Resources\EmploymentContractResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmploymentContract;
use App\Support\EmployeeAuditTrail;
use App\Support\HrFileStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EmploymentContractController extends Controller
{
    use SearchesPaginatedLists;

    private const RELATIONS = ['employee', 'position'];

    private const AUDIT_FIELDS = ['contracts'];

    public function listContracts(int $id): JsonResponse
    {
        $contracts = Employee::findOrFail($id)->contracts()->with(self::RELATIONS)->orderByDesc('start_date')->orderByDesc('id')->get();

        return response()->json(['contracts' => EmploymentContractResource::collection($contracts)]);
    }

    public function listExpiringContracts(ListExpiringContractsRequest $request): JsonResponse
    {
        $windowDays = (int) ($request->validated('days') ?? ListExpiringContractsRequest::DEFAULT_DAYS);
        $contractPage = EmploymentContract::with(self::RELATIONS)
            ->whereHas('employee', fn ($employeeQuery) => $employeeQuery->active())
            ->whereDate('end_date', '>=', today()->toDateString())
            ->whereDate('end_date', '<=', today()->addDays($windowDays)->toDateString())
            ->orderBy('end_date')
            ->orderBy('id')
            ->paginate();

        return response()->json([
            'contracts' => EmploymentContractResource::collection($contractPage->getCollection()),
            'meta' => $this->buildPageMeta($contractPage),
        ]);
    }

    public function createContract(StoreEmploymentContractRequest $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $fileStore = new HrFileStore($employee);
        $storedPath = $fileStore->storeFile($request->file('file'));

        try {
            $contract = DB::transaction(fn () => $this->createWithinTransaction($request, $employee, $fileStore->buildFileAttributes($request->file('file'), $storedPath)), Employee::TRANSACTION_ATTEMPTS);
        } catch (Throwable $failure) {
            $fileStore->deleteFile($storedPath);

            throw $failure;
        }

        return response()->json(['contract' => EmploymentContractResource::make($contract->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateContract(UpdateEmploymentContractRequest $request, int $id): JsonResponse
    {
        $contract = EmploymentContract::findOrFail($id);
        $fileStore = new HrFileStore($contract->employee);
        $storedPath = $request->hasFile('file') ? $fileStore->storeFile($request->file('file')) : null;
        $fileAttributes = $storedPath === null ? [] : $fileStore->buildFileAttributes($request->file('file'), $storedPath);

        try {
            [$contract, $stalePath] = DB::transaction(fn () => $this->updateWithinLock($request, $id, $fileAttributes), Employee::TRANSACTION_ATTEMPTS);
        } catch (Throwable $failure) {
            $fileStore->deleteFile($storedPath);

            throw $failure;
        }

        // the old file goes only after the commit, so a failed update never loses it
        $fileStore->deleteFile($stalePath);

        return response()->json(['contract' => EmploymentContractResource::make($contract->load(self::RELATIONS))]);
    }

    public function deleteContract(Request $request, int $id): Response
    {
        $contract = EmploymentContract::findOrFail($id);
        DB::transaction(function () use ($request, $contract) {
            $contract->delete();
            (new EmployeeAuditTrail($request, $contract->employee))->record(EmployeeAuditLog::ACTION_UPDATE, self::AUDIT_FIELDS);
        }, Employee::TRANSACTION_ATTEMPTS);
        (new HrFileStore($contract->employee))->deleteFile($contract->file_path);

        return response()->noContent();
    }

    public function downloadContract(Request $request, int $id): Response
    {
        $contract = EmploymentContract::findOrFail($id);
        $downloadResponse = (new HrFileStore($contract->employee))->buildDownloadResponse($contract);

        if (! $downloadResponse instanceof JsonResponse) {
            (new EmployeeAuditTrail($request, $contract->employee))->record(EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD, ['employment_contract:'.$contract->id]);
        }

        return $downloadResponse;
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $fileAttributes
     */
    private function createWithinTransaction(StoreEmploymentContractRequest $request, Employee $employee, array $fileAttributes): EmploymentContract
    {
        $contract = $employee->contracts()->create([
            ...$request->buildContractAttributes(),
            ...$fileAttributes,
            'uploaded_by_user_id' => $request->user()->id,
        ]);
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, self::AUDIT_FIELDS);

        return $contract;
    }

    /**
     * @param  array<string, mixed>  $fileAttributes
     * @return array{0: EmploymentContract, 1: string|null} the saved contract and the replaced file path
     */
    private function updateWithinLock(UpdateEmploymentContractRequest $request, int $id, array $fileAttributes): array
    {
        $contract = EmploymentContract::lockForUpdate()->findOrFail($id);
        $stalePath = $fileAttributes === [] ? null : $contract->file_path;
        $contract->forceFill([...$request->buildContractAttributes(), ...$fileAttributes])->save();
        (new EmployeeAuditTrail($request, $contract->employee))->record(EmployeeAuditLog::ACTION_UPDATE, self::AUDIT_FIELDS);

        return [$contract, $stalePath];
    }
}
