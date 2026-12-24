<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListJobOpeningsRequest;
use App\Http\Requests\StoreJobOpeningRequest;
use App\Http\Requests\UpdateJobOpeningRequest;
use App\Http\Requests\UpdateJobOpeningStatusRequest;
use App\Http\Resources\JobOpeningResource;
use App\Models\Employee;
use App\Models\JobOpening;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class JobOpeningController extends Controller
{
    use SearchesPaginatedLists;

    private const RELATIONS = ['position', 'department'];

    public function listOpenings(ListJobOpeningsRequest $request): JsonResponse
    {
        $openingPage = JobOpening::with(self::RELATIONS)->withCount('applications')
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->when($request->filled('position_id'), fn ($query) => $query->where('position_id', $request->validated('position_id')))
            ->when($request->filled('department_id'), fn ($query) => $query->where('department_id', $request->validated('department_id')))
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'job_openings' => JobOpeningResource::collection($openingPage->getCollection()),
            'meta' => $this->buildPageMeta($openingPage),
        ]);
    }

    public function createOpening(StoreJobOpeningRequest $request): JsonResponse
    {
        $opening = JobOpening::create($request->validated());

        return response()->json(['job_opening' => $this->makeResource($opening)], Response::HTTP_CREATED);
    }

    public function showOpening(int $id): JsonResponse
    {
        return response()->json(['job_opening' => $this->makeResource(JobOpening::findOrFail($id))]);
    }

    public function updateOpening(UpdateJobOpeningRequest $request, int $id): JsonResponse
    {
        $opening = JobOpening::findOrFail($id);
        $opening->fill($request->validated())->save();

        return response()->json(['job_opening' => $this->makeResource($opening)]);
    }

    public function changeStatus(UpdateJobOpeningStatusRequest $request, int $id): JsonResponse
    {
        JobOpening::findOrFail($id);
        $opening = DB::transaction(fn () => $this->changeStatusWithinLock($request->validated('status'), $id), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['job_opening' => $this->makeResource($opening)]);
    }

    public function deleteOpening(int $id): Response
    {
        JobOpening::findOrFail($id);
        DB::transaction(function () use ($id) {
            $opening = JobOpening::lockForUpdate()->findOrFail($id);

            if ($opening->applications()->exists()) {
                throw ValidationException::withMessages(['job_opening' => JobOpening::HAS_APPLICATIONS_MESSAGE]);
            }

            $opening->delete();
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    // an opening has no text search
    protected function getSearchColumns(): array
    {
        return [];
    }

    private function changeStatusWithinLock(string $status, int $id): JobOpening
    {
        $opening = JobOpening::lockForUpdate()->findOrFail($id);

        if ($opening->status === $status) {
            throw ValidationException::withMessages(['status' => JobOpening::SAME_STATUS_MESSAGE]);
        }

        $opening->applyStatus($status);

        return $opening;
    }

    private function makeResource(JobOpening $opening): JobOpeningResource
    {
        return JobOpeningResource::make($opening->load(self::RELATIONS)->loadCount('applications'));
    }
}
