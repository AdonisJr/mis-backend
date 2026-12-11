<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListStatutoryTableVersionsRequest;
use App\Http\Requests\StoreStatutoryTableVersionRequest;
use App\Http\Requests\UpdateStatutoryTableVersionRequest;
use App\Http\Resources\StatutoryTableVersionDetailResource;
use App\Http\Resources\StatutoryTableVersionResource;
use App\Models\StatutoryTableVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StatutoryTableController extends Controller
{
    use SearchesPaginatedLists;

    public const NOT_EDITABLE_MESSAGE = 'An active version cannot be edited or deleted. Add a new version instead.';

    public const ALREADY_ACTIVE_MESSAGE = 'The version is already active.';

    public const ACTIVATE_ORDER_MESSAGE = 'A version must start after the latest active version of its agency.';

    public function listVersions(ListStatutoryTableVersionsRequest $request): JsonResponse
    {
        $versionPage = StatutoryTableVersion::query()
            ->when($request->filled('agency'), fn ($query) => $query->where('agency', $request->validated('agency')))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'statutory_tables' => StatutoryTableVersionResource::collection($versionPage->getCollection()),
            'meta' => $this->buildPageMeta($versionPage),
        ]);
    }

    public function showVersion(int $id): JsonResponse
    {
        return $this->buildDetailResponse(StatutoryTableVersion::findOrFail($id));
    }

    public function createVersion(StoreStatutoryTableVersionRequest $request): JsonResponse
    {
        $sourceVersion = $request->findSourceVersion();
        $createdVersion = DB::transaction(fn () => $this->createWithinLock($request, $sourceVersion), StatutoryTableVersion::TRANSACTION_ATTEMPTS);

        return $this->buildDetailResponse($createdVersion, Response::HTTP_CREATED);
    }

    public function updateVersion(UpdateStatutoryTableVersionRequest $request, int $id): JsonResponse
    {
        StatutoryTableVersion::findOrFail($id);

        return DB::transaction(fn () => $this->updateWithinLock($request, $id), StatutoryTableVersion::TRANSACTION_ATTEMPTS);
    }

    public function deleteVersion(int $id): Response|JsonResponse
    {
        StatutoryTableVersion::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), StatutoryTableVersion::TRANSACTION_ATTEMPTS);
    }

    public function activateVersion(int $id): JsonResponse
    {
        StatutoryTableVersion::findOrFail($id);

        return DB::transaction(fn () => $this->activateWithinLock($id), StatutoryTableVersion::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function createWithinLock(StoreStatutoryTableVersionRequest $request, StatutoryTableVersion $sourceVersion): StatutoryTableVersion
    {
        $this->lockAgencyVersions($sourceVersion->agency);
        $newVersion = $request->buildCandidateVersion();
        $this->rejectOverlap($newVersion);
        $newVersion->save();
        $newVersion->rowsRelation()->createMany($sourceVersion->listRows()->map(fn ($row) => $row->only($row->getFillable()))->all());

        return $newVersion;
    }

    private function updateWithinLock(UpdateStatutoryTableVersionRequest $request, int $id): JsonResponse
    {
        $version = $this->lockVersion($id);

        if (! $version->isEditable()) {
            return $this->buildNotEditableResponse();
        }

        $version->fill($request->buildHeaderAttributes());
        $this->rejectOverlap($version);
        $version->save();
        $version->rowsRelation()->delete();
        $version->rowsRelation()->createMany($request->buildRowAttributes());

        return $this->buildDetailResponse($version);
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        $version = $this->lockVersion($id);

        if (! $version->isEditable()) {
            return $this->buildNotEditableResponse();
        }

        $version->rowsRelation()->delete();
        $version->delete();

        return response()->noContent();
    }

    private function activateWithinLock(int $id): JsonResponse
    {
        $version = $this->lockVersion($id);
        $latestActiveVersion = $version->findLatestActive();

        if ($version->isActive()) {
            return response()->json(['message' => self::ALREADY_ACTIVE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($latestActiveVersion !== null && $version->effective_from->lessThanOrEqualTo($latestActiveVersion->effective_from)) {
            return response()->json(['message' => self::ACTIVATE_ORDER_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($version->findOverlappingVersion() !== null) {
            return response()->json(['message' => StoreStatutoryTableVersionRequest::OVERLAP_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($latestActiveVersion !== null && $latestActiveVersion->effective_to === null) {
            $latestActiveVersion->forceFill(['effective_to' => $version->effective_from->copy()->subDay()->toDateString()])->save();
        }

        $version->forceFill(['status' => StatutoryTableVersion::STATUS_ACTIVE, 'activated_at' => now()])->save();

        return $this->buildDetailResponse($version);
    }

    /**
     * @return Collection<int, StatutoryTableVersion>
     */
    private function lockAgencyVersions(string $agency): Collection
    {
        return StatutoryTableVersion::where('agency', $agency)->orderBy('id')->lockForUpdate()->get();
    }

    private function lockVersion(int $id): StatutoryTableVersion
    {
        $agency = StatutoryTableVersion::findOrFail($id)->agency;

        return $this->lockAgencyVersions($agency)->firstWhere('id', $id) ?? StatutoryTableVersion::findOrFail($id);
    }

    private function rejectOverlap(StatutoryTableVersion $version): void
    {
        if ($version->findOverlappingVersion() === null) {
            return;
        }

        throw ValidationException::withMessages(['effective_from' => StoreStatutoryTableVersionRequest::OVERLAP_MESSAGE]);
    }

    private function buildNotEditableResponse(): JsonResponse
    {
        return response()->json(['message' => self::NOT_EDITABLE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function buildDetailResponse(StatutoryTableVersion $version, int $status = Response::HTTP_OK): JsonResponse
    {
        $version->load(StatutoryTableVersion::ROW_RELATIONS[$version->agency]);

        return response()->json(['statutory_table' => StatutoryTableVersionDetailResource::make($version)], $status);
    }
}
