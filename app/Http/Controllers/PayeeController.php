<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListPayeesRequest;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\StorePayeeRequest;
use App\Http\Requests\UpdatePayeeRequest;
use App\Http\Resources\PayeeResource;
use App\Models\Payee;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PayeeController extends Controller
{
    use SearchesPaginatedLists;

    public const USED_DELETE_MESSAGE = 'The payee is used on a voucher and cannot be deleted. Deactivate it instead.';

    private const SEARCH_COLUMNS = ['name', 'tin'];

    public function listPayees(ListPayeesRequest $request): JsonResponse
    {
        $listQuery = Payee::with('defaultExpenseAccount')
            ->withExists('vouchers')
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->orderBy('name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $payeePage = $listQuery->paginate();

        return response()->json([
            'payees' => PayeeResource::collection($payeePage->getCollection()),
            'meta' => $this->buildPageMeta($payeePage),
        ]);
    }

    public function showPayee(int $id): JsonResponse
    {
        return response()->json(['payee' => PayeeResource::make(Payee::with('defaultExpenseAccount')->findOrFail($id))]);
    }

    public function createPayee(StorePayeeRequest $request): JsonResponse
    {
        $payee = DB::transaction(fn () => $this->createWithinLock($request), Payee::TRANSACTION_ATTEMPTS);

        return response()->json(['payee' => PayeeResource::make($payee->load('defaultExpenseAccount'))], Response::HTTP_CREATED);
    }

    public function updatePayee(UpdatePayeeRequest $request, int $id): JsonResponse
    {
        $storedPayee = Payee::findOrFail($id);
        $payee = DB::transaction(fn () => $this->updateWithinLock($request, $storedPayee), Payee::TRANSACTION_ATTEMPTS);

        return response()->json(['payee' => PayeeResource::make($payee->load('defaultExpenseAccount'))]);
    }

    public function deactivatePayee(int $id): JsonResponse
    {
        return $this->saveActiveState(Payee::findOrFail($id), false);
    }

    public function reactivatePayee(int $id): JsonResponse
    {
        return $this->saveActiveState(Payee::findOrFail($id), true);
    }

    public function deletePayee(int $id): Response|JsonResponse
    {
        Payee::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), Payee::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StorePayeeRequest $request): Payee
    {
        $this->rejectTakenName((string) $request->validated('name'), null);

        return Payee::create($request->validated());
    }

    private function updateWithinLock(UpdatePayeeRequest $request, Payee $storedPayee): Payee
    {
        $payee = Payee::lockForUpdate()->findOrFail($storedPayee->id);
        $this->rejectTakenName((string) $request->validated('name'), $payee->id);
        // a full replace: an optional field left out of the body is cleared
        $payee->update([...array_fill_keys($payee->getFillable(), null), ...$request->validated()]);

        return $payee;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so a voucher created for this payee cannot slip in between the used check and the delete
        $payee = Payee::lockForUpdate()->findOrFail($id);

        if ($payee->isUsed()) {
            return response()->json(['message' => self::USED_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $payee->delete();

        return response()->noContent();
    }

    private function rejectTakenName(string $name, ?int $ownId): void
    {
        $sameNameQuery = Payee::withSameName($name)->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId));

        if ($sameNameQuery->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['name' => StorePayeeRequest::NAME_TAKEN_MESSAGE]);
        }
    }

    private function saveActiveState(Payee $payee, bool $isActive): JsonResponse
    {
        $payee->forceFill(['is_active' => $isActive])->save();

        return response()->json(['payee' => PayeeResource::make($payee->load('defaultExpenseAccount'))]);
    }
}
