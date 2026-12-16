<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListPayrollRunsRequest;
use App\Http\Requests\StorePayrollRunRequest;
use App\Http\Resources\PayrollRunDetailResource;
use App\Http\Resources\PayrollRunResource;
use App\Models\EmployeeAuditLog;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Support\EmployeeAuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PayrollRunController extends Controller
{
    use SearchesPaginatedLists;

    public const HAS_RUN_MESSAGE = 'The pay period already has a payroll run.';

    public const PERIOD_NOT_OPEN_MESSAGE = 'The pay period is not open.';

    public const LATER_PERIOD_MESSAGE = 'A later pay period is already approved. Use an off-cycle run.';

    private const LIST_RELATIONS = ['payPeriod.paySchedule', 'preparer', 'computer', 'approver', 'canceller', 'preparers'];

    public function listRuns(ListPayrollRunsRequest $request): JsonResponse
    {
        $runPage = PayrollRun::query()
            ->with(self::LIST_RELATIONS)
            ->withCount(['lines as '.PayrollRun::BLOCKED_COUNT_ATTRIBUTE => fn (Builder $query) => $query->where('is_blocked', true)])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->validated('status')))
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->validated('type')))
            ->when($request->filled('pay_period_id'), fn ($query) => $query->where('pay_period_id', $request->validated('pay_period_id')))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDate('pay_date', '>=', $request->validated('date_from')))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDate('pay_date', '<=', $request->validated('date_to')))
            ->orderByDesc('pay_date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'payroll_runs' => PayrollRunResource::collection($runPage->getCollection()),
            'meta' => $this->buildPageMeta($runPage),
        ]);
    }

    public function createRun(StorePayrollRunRequest $request): JsonResponse
    {
        $run = DB::transaction(fn () => $this->createWithinLock($request), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->json(['payroll_run' => PayrollRunResource::make($run->loadHeader())], Response::HTTP_CREATED);
    }

    public function showRun(Request $request, int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id)->loadHeader();
        (new EmployeeAuditTrail($request, null))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['payroll_run:'.$run->id]);

        return response()->json(['payroll_run' => PayrollRunDetailResource::make($run)]);
    }

    // the run list has no text search
    protected function getSearchColumns(): array
    {
        return [];
    }

    private function createWithinLock(StorePayrollRunRequest $request): PayrollRun
    {
        $isRegular = $request->validated('type') === PayrollRun::TYPE_REGULAR;
        $run = $isRegular ? $this->createRegularRun($request) : $this->createOffCycleRun($request);
        $run->forceFill(['prepared_by' => $request->user()->id])->save();
        $run->addPreparer($request->user());

        return $run;
    }

    // the period row is locked first, so two creates for one period cannot both pass the live-run check
    private function createRegularRun(StorePayrollRunRequest $request): PayrollRun
    {
        $period = PayPeriod::lockForUpdate()->findOrFail($request->validated('pay_period_id'));
        $this->assertPeriodAvailable($period);

        return new PayrollRun([
            'type' => PayrollRun::TYPE_REGULAR,
            'pay_period_id' => $period->id,
            'pay_date' => $period->pay_date->toDateString(),
            'month_start' => $period->end_date->startOfMonth()->toDateString(),
        ]);
    }

    private function createOffCycleRun(StorePayrollRunRequest $request): PayrollRun
    {
        $payDate = CarbonImmutable::parse($request->validated('pay_date'));
        $run = new PayrollRun(['type' => PayrollRun::TYPE_OFF_CYCLE, 'pay_date' => $payDate->toDateString(), 'month_start' => $payDate->startOfMonth()->toDateString()]);
        $run->forceFill(['prepared_by' => $request->user()->id])->save();

        foreach ($request->validated('employee_ids') as $employeeId) {
            $run->members()->create(['employee_id' => $employeeId]);
        }

        return $run;
    }

    private function assertPeriodAvailable(PayPeriod $period): void
    {
        $message = match (true) {
            ! $period->isOpen() => self::PERIOD_NOT_OPEN_MESSAGE,
            PayrollRun::liveRegularFor($period->id)->exists() => self::HAS_RUN_MESSAGE,
            PayrollRun::hasLockedRunAfter($period) => self::LATER_PERIOD_MESSAGE,
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['pay_period_id' => $message]);
        }
    }
}
