<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListBankDepositsRequest;
use App\Http\Requests\StoreBankDepositRequest;
use App\Http\Requests\VoidBankDepositRequest;
use App\Http\Resources\BankDepositResource;
use App\Http\Resources\CashierCloseoutRowResource;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Support\BillingPosting;
use App\Support\DepositNumberAllocator;
use App\Support\PaymentAllocation;
use App\Support\UndepositedCollectionsBuilder;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class BankDepositController extends Controller
{
    use SearchesPaginatedLists;

    public const OVER_CAP_MESSAGE_FORMAT = 'The amount exceeds the undeposited balance of %s.';

    public const ALREADY_VOIDED_MESSAGE = 'The deposit is already voided.';

    private const SEARCH_COLUMNS = ['bank_deposits.deposit_number', 'bank_deposits.slip_reference'];

    private const MONEY_SCALE = 2;

    public function listDeposits(ListBankDepositsRequest $request): JsonResponse
    {
        $listQuery = BankDeposit::with(BankDeposit::ROW_RELATIONS)
            // whereDate: the stored date may carry a time part, which would drop the inclusive end day
            ->when($request->filled('date_from'), fn (Builder $query) => $query->whereDate('bank_deposits.deposit_date', '>=', $request->validated('date_from')))
            ->when($request->filled('date_to'), fn (Builder $query) => $query->whereDate('bank_deposits.deposit_date', '<=', $request->validated('date_to')))
            ->when($request->validated('status') === BankDeposit::STATUS_VALID, fn (Builder $query) => $query->valid())
            ->when($request->validated('status') === BankDeposit::STATUS_VOIDED, fn (Builder $query) => $query->voided())
            ->orderByDesc('bank_deposits.deposit_date')
            ->orderByDesc('bank_deposits.id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $depositPage = $listQuery->paginate();

        return response()->json([
            'bank_deposits' => BankDepositResource::collection($depositPage->getCollection()),
            'meta' => $this->buildPageMeta($depositPage),
        ]);
    }

    public function showDeposit(int $id): JsonResponse
    {
        return response()->json(['bank_deposit' => BankDepositResource::make(BankDeposit::with(BankDeposit::ROW_RELATIONS)->findOrFail($id))]);
    }

    public function listUndeposited(): JsonResponse
    {
        $undeposited = UndepositedCollectionsBuilder::build();

        return response()->json([
            'undeposited_closeouts' => CashierCloseoutRowResource::collection($undeposited['closeouts']),
            'undeposited_total' => $undeposited['undeposited_total'],
        ]);
    }

    public function createDeposit(StoreBankDepositRequest $request): JsonResponse
    {
        $deposit = DB::transaction(fn () => $this->createWithinLock($request), BankDeposit::TRANSACTION_ATTEMPTS);

        return response()->json(['bank_deposit' => BankDepositResource::make($deposit)], Response::HTTP_CREATED);
    }

    public function voidDeposit(VoidBankDepositRequest $request, int $id): JsonResponse
    {
        $storedDeposit = BankDeposit::findOrFail($id);
        $deposit = DB::transaction(fn () => $this->voidWithinLock($request, $storedDeposit), BankDeposit::TRANSACTION_ATTEMPTS);

        return response()->json(['bank_deposit' => BankDepositResource::make($deposit)]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreBankDepositRequest $request): BankDeposit
    {
        $submittedLines = collect($request->validated('closeouts'));
        // lock order closeouts (id asc) -> counter -> journal, so two deposits cannot deadlock
        $closeoutsById = CashierCloseout::whereIn('id', $submittedLines->pluck('cashier_closeout_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $this->guardCaps($submittedLines, $closeoutsById);
        $cashTotal = PaymentAllocation::sumAmounts($submittedLines->pluck('cash_amount')->map(fn ($amount) => (string) $amount));
        $checkTotal = PaymentAllocation::sumAmounts($submittedLines->pluck('check_amount')->map(fn ($amount) => (string) $amount));

        $deposit = new BankDeposit($request->safe()->only(['slip_reference', 'remarks']));
        $deposit->forceFill([
            // allocated after every check so a refused deposit never reaches the counter
            'deposit_number' => DepositNumberAllocator::allocateNext(),
            'deposit_date' => $request->validated('deposit_date'),
            'bank_account_id' => (int) $request->validated('bank_account_id'),
            'cash_amount' => (string) $cashTotal->toScale(self::MONEY_SCALE),
            'check_amount' => (string) $checkTotal->toScale(self::MONEY_SCALE),
            'amount' => (string) $cashTotal->plus($checkTotal)->toScale(self::MONEY_SCALE),
            'recorded_by' => $request->user()->id,
        ])->save();
        $this->attachCloseouts($deposit, $submittedLines, $closeoutsById);

        $deposit->load(BankDeposit::ROW_RELATIONS);
        (new BillingPosting($request->user()))->postDeposit($deposit);

        return $deposit;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $submittedLines
     * @param  Collection<int, CashierCloseout>  $closeoutsById
     */
    private function guardCaps(Collection $submittedLines, Collection $closeoutsById): void
    {
        foreach ($submittedLines as $lineIndex => $submittedLine) {
            $closeout = $closeoutsById->get((int) $submittedLine['cashier_closeout_id']);
            $lineAmount = BigDecimal::of((string) $submittedLine['cash_amount'])->plus((string) $submittedLine['check_amount']);

            if ($lineAmount->isGreaterThan($closeout->calculateRemainingAmount())) {
                throw ValidationException::withMessages([
                    'closeouts.'.$lineIndex.'.amount' => sprintf(self::OVER_CAP_MESSAGE_FORMAT, $closeout->calculateRemainingAmount()),
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $submittedLines
     * @param  Collection<int, CashierCloseout>  $closeoutsById
     */
    private function attachCloseouts(BankDeposit $deposit, Collection $submittedLines, Collection $closeoutsById): void
    {
        foreach ($submittedLines as $submittedLine) {
            $cashAmount = BigDecimal::of((string) $submittedLine['cash_amount'])->toScale(self::MONEY_SCALE);
            $checkAmount = BigDecimal::of((string) $submittedLine['check_amount'])->toScale(self::MONEY_SCALE);
            $closeout = $closeoutsById->get((int) $submittedLine['cashier_closeout_id']);
            $deposit->closeouts()->attach($closeout->id, [
                'cash_amount' => (string) $cashAmount,
                'check_amount' => (string) $checkAmount,
                'amount' => (string) $cashAmount->plus($checkAmount),
            ]);
            $closeout->adjustDepositedTotals($cashAmount, $checkAmount);
        }
    }

    private function voidWithinLock(VoidBankDepositRequest $request, BankDeposit $storedDeposit): BankDeposit
    {
        // re-read under the lock: a second tab may have voided this row meanwhile
        $deposit = BankDeposit::lockForUpdate()->findOrFail($storedDeposit->id);

        if ($deposit->isVoided()) {
            throw ValidationException::withMessages(['bank_deposit' => self::ALREADY_VOIDED_MESSAGE]);
        }

        $deposit->forceFill([
            'voided_at' => now(),
            'voided_by' => $request->user()->id,
            'void_reason' => $request->validated('void_reason'),
        ])->save();
        $this->releaseCloseouts($deposit);
        $deposit->load(BankDeposit::ROW_RELATIONS);
        (new BillingPosting($request->user()))->reverseDeposit($deposit);

        return $deposit;
    }

    private function releaseCloseouts(BankDeposit $deposit): void
    {
        $linkedCloseouts = $deposit->closeouts()->orderBy('cashier_closeouts.id')->lockForUpdate()->get();

        foreach ($linkedCloseouts as $closeout) {
            $closeout->adjustDepositedTotals(BigDecimal::of($closeout->pivot->cash_amount)->negated(), BigDecimal::of($closeout->pivot->check_amount)->negated());
        }
    }
}
