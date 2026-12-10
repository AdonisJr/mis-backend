<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListDisbursementVouchersRequest;
use App\Http\Requests\ReleaseDisbursementVoucherRequest;
use App\Http\Requests\StoreDisbursementVoucherRequest;
use App\Http\Requests\UpdateDisbursementVoucherRequest;
use App\Http\Requests\VoidDisbursementVoucherRequest;
use App\Http\Resources\DisbursementVoucherResource;
use App\Http\Resources\DisbursementVoucherRowResource;
use App\Models\Account;
use App\Models\DisbursementVoucher;
use App\Models\Payee;
use App\Support\BillingPosting;
use App\Support\JournalPosting;
use App\Support\VoucherNumberAllocator;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class DisbursementVoucherController extends Controller
{
    use SearchesPaginatedLists;

    public const NOT_DRAFT_MESSAGE = 'Only a draft voucher can be changed or approved.';

    public const SELF_APPROVAL_MESSAGE = 'The preparer cannot approve this voucher. Another admin must approve it.';

    public const NOT_APPROVED_MESSAGE = 'Only an approved voucher can be released.';

    public const NOT_CANCELLABLE_MESSAGE = 'Only a draft or approved voucher can be cancelled.';

    public const NOT_RELEASED_MESSAGE = 'Only a released voucher can be voided.';

    public const RELEASE_BEFORE_VOUCHER_MESSAGE = 'The release date cannot be before the voucher date.';

    private const SEARCH_COLUMNS = ['disbursement_vouchers.voucher_number', 'disbursement_vouchers.particulars', 'disbursement_vouchers.reference_no'];

    private const POSTING_RELATIONS = ['payee', 'sourceAccount', 'lines.account'];

    public function listVouchers(ListDisbursementVouchersRequest $request): JsonResponse
    {
        $listQuery = DisbursementVoucher::with(DisbursementVoucher::ROW_RELATIONS)
            ->when($request->filled('status'), fn (Builder $query) => $query->where('disbursement_vouchers.status', $request->validated('status')))
            ->when($request->filled('payee_id'), fn (Builder $query) => $query->where('disbursement_vouchers.payee_id', $request->validated('payee_id')))
            ->when($request->filled('payment_method'), fn (Builder $query) => $query->where('disbursement_vouchers.payment_method', $request->validated('payment_method')))
            // whereDate: the stored date may carry a time part, which would drop the inclusive end day
            ->when($request->filled('date_from'), fn (Builder $query) => $query->whereDate('disbursement_vouchers.voucher_date', '>=', $request->validated('date_from')))
            ->when($request->filled('date_to'), fn (Builder $query) => $query->whereDate('disbursement_vouchers.voucher_date', '<=', $request->validated('date_to')))
            ->orderByDesc('disbursement_vouchers.voucher_date')
            ->orderByDesc('disbursement_vouchers.id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $voucherPage = $listQuery->paginate();

        return response()->json([
            'disbursement_vouchers' => DisbursementVoucherRowResource::collection($voucherPage->getCollection()),
            'meta' => $this->buildPageMeta($voucherPage),
        ]);
    }

    public function showVoucher(int $id): JsonResponse
    {
        return $this->buildVoucherResponse(DisbursementVoucher::findOrFail($id));
    }

    public function createVoucher(StoreDisbursementVoucherRequest $request): JsonResponse
    {
        $voucher = DB::transaction(fn () => $this->createWithinLock($request), DisbursementVoucher::TRANSACTION_ATTEMPTS);

        return $this->buildVoucherResponse($voucher, Response::HTTP_CREATED);
    }

    public function updateVoucher(UpdateDisbursementVoucherRequest $request, int $id): JsonResponse
    {
        $storedVoucher = DisbursementVoucher::findOrFail($id);
        $voucher = DB::transaction(fn () => $this->updateWithinLock($request, $storedVoucher), DisbursementVoucher::TRANSACTION_ATTEMPTS);

        return $this->buildVoucherResponse($voucher);
    }

    public function approveVoucher(Request $request, int $id): JsonResponse
    {
        return $this->buildVoucherResponse($this->changeLockedVoucher($id, fn (DisbursementVoucher $voucher) => $this->approveLocked($request, $voucher)));
    }

    public function releaseVoucher(ReleaseDisbursementVoucherRequest $request, int $id): JsonResponse
    {
        return $this->buildVoucherResponse($this->changeLockedVoucher($id, fn (DisbursementVoucher $voucher) => $this->releaseLocked($request, $voucher)));
    }

    public function cancelVoucher(Request $request, int $id): JsonResponse
    {
        return $this->buildVoucherResponse($this->changeLockedVoucher($id, fn (DisbursementVoucher $voucher) => $this->cancelLocked($request, $voucher)));
    }

    public function voidVoucher(VoidDisbursementVoucherRequest $request, int $id): JsonResponse
    {
        return $this->buildVoucherResponse($this->changeLockedVoucher($id, fn (DisbursementVoucher $voucher) => $this->voidLocked($request, $voucher)));
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function buildVoucherResponse(DisbursementVoucher $voucher, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['disbursement_voucher' => DisbursementVoucherResource::make($voucher->load(DisbursementVoucher::DETAIL_RELATIONS))], $status);
    }

    /** Lock order is payee, voucher, then lines, so a payee delete and a voucher write cannot deadlock. */
    private function createWithinLock(StoreDisbursementVoucherRequest $request): DisbursementVoucher
    {
        $this->lockActivePayee((int) $request->validated('payee_id'), null);

        $voucher = new DisbursementVoucher($request->safe()->except('lines'));
        $voucher->forceFill(['prepared_by' => $request->user()->id])->save();
        $voucher->lines()->createMany($request->validated('lines'));

        return $voucher;
    }

    private function updateWithinLock(UpdateDisbursementVoucherRequest $request, DisbursementVoucher $storedVoucher): DisbursementVoucher
    {
        $this->lockActivePayee((int) $request->validated('payee_id'), $storedVoucher->payee_id);
        $voucher = DisbursementVoucher::lockForWrite($storedVoucher->id);
        $this->requireStatus($voucher->isDraft(), self::NOT_DRAFT_MESSAGE);

        // a full replace: an optional field left out of the body is cleared
        $voucher->update(['reference_no' => null, 'atc_code' => null, ...$request->safe()->except('lines')]);
        $voucher->lines()->delete();
        $voucher->lines()->createMany($request->validated('lines'));

        return $voucher;
    }

    private function lockActivePayee(int $payeeId, ?int $keptPayeeId): void
    {
        $payee = Payee::lockForUpdate()->findOrFail($payeeId);

        if ($payee->is_active || $payee->id === $keptPayeeId) {
            return;
        }

        throw ValidationException::withMessages(['payee_id' => StoreDisbursementVoucherRequest::PAYEE_INACTIVE_MESSAGE]);
    }

    /** @param  Closure(DisbursementVoucher): DisbursementVoucher  $change */
    private function changeLockedVoucher(int $id, Closure $change): DisbursementVoucher
    {
        return DB::transaction(fn () => $change(DisbursementVoucher::lockForWrite($id)), DisbursementVoucher::TRANSACTION_ATTEMPTS);
    }

    private function approveLocked(Request $request, DisbursementVoucher $voucher): DisbursementVoucher
    {
        $this->requireStatus($voucher->isDraft(), self::NOT_DRAFT_MESSAGE);

        if ($voucher->prepared_by === (int) $request->user()->id) {
            throw ValidationException::withMessages(['approver' => self::SELF_APPROVAL_MESSAGE]);
        }

        $voucher->forceFill([
            // allocated after every check so a refused approval never reaches the counter
            'voucher_number' => VoucherNumberAllocator::allocateNext(),
            'status' => DisbursementVoucher::STATUS_APPROVED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ])->save();

        return $voucher;
    }

    private function releaseLocked(ReleaseDisbursementVoucherRequest $request, DisbursementVoucher $voucher): DisbursementVoucher
    {
        $this->requireStatus($voucher->isApproved(), self::NOT_APPROVED_MESSAGE);
        $this->requireReleasable($request, $voucher);
        $isCheck = $voucher->payment_method === DisbursementVoucher::METHOD_CHECK;
        $isBankTransfer = $voucher->payment_method === DisbursementVoucher::METHOD_BANK_TRANSFER;

        $voucher->forceFill([
            'status' => DisbursementVoucher::STATUS_RELEASED,
            'release_date' => $request->validated('release_date'),
            'check_number' => $isCheck ? $request->validated('check_number') : null,
            'check_date' => $isCheck ? $request->validated('check_date') : null,
            'bank_reference' => $isBankTransfer ? $request->validated('bank_reference') : null,
            'released_by' => $request->user()->id,
            'released_at' => now(),
        ])->save();
        $voucher->load(self::POSTING_RELATIONS);
        (new BillingPosting($request->user()))->postVoucher($voucher);

        return $voucher;
    }

    private function requireReleasable(ReleaseDisbursementVoucherRequest $request, DisbursementVoucher $voucher): void
    {
        if ($request->validated('release_date') < $voucher->voucher_date->toDateString()) {
            throw ValidationException::withMessages(['release_date' => self::RELEASE_BEFORE_VOUCHER_MESSAGE]);
        }

        if (! Account::findOrFail($voucher->source_account_id)->is_active) {
            throw ValidationException::withMessages(['source_account_id' => JournalPosting::ACCOUNT_INACTIVE_MESSAGE]);
        }
    }

    private function cancelLocked(Request $request, DisbursementVoucher $voucher): DisbursementVoucher
    {
        $this->requireStatus($voucher->isCancellable(), self::NOT_CANCELLABLE_MESSAGE);

        $voucher->forceFill([
            'status' => DisbursementVoucher::STATUS_CANCELLED,
            'cancelled_by' => $request->user()->id,
            'cancelled_at' => now(),
        ])->save();

        return $voucher;
    }

    private function voidLocked(VoidDisbursementVoucherRequest $request, DisbursementVoucher $voucher): DisbursementVoucher
    {
        $this->requireStatus($voucher->isReleased(), self::NOT_RELEASED_MESSAGE);

        $voucher->forceFill([
            'status' => DisbursementVoucher::STATUS_VOIDED,
            'voided_by' => $request->user()->id,
            'voided_at' => now(),
            'void_reason' => $request->validated('void_reason'),
        ])->save();
        $voucher->load(self::POSTING_RELATIONS);
        (new BillingPosting($request->user()))->reverseVoucher($voucher);

        return $voucher;
    }

    private function requireStatus(bool $isAllowed, string $message): void
    {
        if (! $isAllowed) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }
}
