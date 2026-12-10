<?php

namespace App\Support;

use App\Models\Assessment;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/** Collections cards: school-wide totals and receivables for accounting roles, the cashier's own day for everyone else. */
class CollectionsDashboardBuilder
{
    public const SCOPE_SCHOOL = 'school';

    public const SCOPE_OWN = 'own';

    public const DAILY_DAYS = 30;

    public function __construct(private readonly User $viewer, private readonly string $today) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        return $this->viewer->hasAnyRole(Role::ACCOUNTING_ROLES) ? $this->buildSchoolView() : $this->buildOwnView();
    }

    /** @return array<string, mixed> */
    private function buildSchoolView(): array
    {
        $dayEnd = CarbonImmutable::parse($this->today);
        $dailyStart = $dayEnd->subDays(self::DAILY_DAYS - 1);
        $monthStart = $dayEnd->startOfMonth();
        $windowPayments = Payment::valid()
            ->whereDate('payments.payment_date', '>=', $dailyStart->min($monthStart)->toDateString())
            ->whereDate('payments.payment_date', '<=', $this->today)
            ->get(['payments.payment_date', 'payments.amount']);
        $paymentsByDate = $windowPayments->groupBy(fn (Payment $payment) => $payment->payment_date->toDateString());
        $monthPayments = $windowPayments->filter(fn (Payment $payment) => $payment->payment_date->greaterThanOrEqualTo($monthStart));

        return [
            'scope' => self::SCOPE_SCHOOL,
            'date' => $this->today,
            'today' => $this->summarisePayments($paymentsByDate->get($this->today, collect())),
            'month' => ['from' => $monthStart->toDateString(), ...$this->summarisePayments($monthPayments)],
            'daily' => $this->buildDailySeries($paymentsByDate),
            'outstanding_ar' => $this->calculateOutstandingAr(),
            'government_claims_outstanding' => $this->calculateGovernmentOutstanding(),
        ];
    }

    /** @return array<string, mixed> */
    private function buildOwnView(): array
    {
        $ownPayments = Payment::valid()
            ->where('payments.recorded_by', $this->viewer->id)
            ->with('recorderClosedCloseouts')
            ->get();
        $todayPayments = $ownPayments->filter(fn (Payment $payment) => $payment->payment_date->toDateString() === $this->today);

        return [
            'scope' => self::SCOPE_OWN,
            'date' => $this->today,
            'today' => $this->summarisePayments($todayPayments),
            'open_total' => $this->calculateOpenTotal($ownPayments),
        ];
    }

    /**
     * @param  Collection<int, Payment>  $payments
     * @return array{count: int, total: string}
     */
    private function summarisePayments(Collection $payments): array
    {
        return [
            'count' => $payments->count(),
            'total' => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts($payments->pluck('amount'))),
        ];
    }

    /**
     * @param  Collection<string, Collection<int, Payment>>  $paymentsByDate
     * @return list<array{date: string, count: int, total: string}>
     */
    private function buildDailySeries(Collection $paymentsByDate): array
    {
        $dailyRows = [];
        $dayEnd = CarbonImmutable::parse($this->today);

        foreach (CarbonPeriod::create($dayEnd->subDays(self::DAILY_DAYS - 1), $dayEnd) as $day) {
            $dailyRows[] = ['date' => $day->toDateString(), ...$this->summarisePayments($paymentsByDate->get($day->toDateString(), collect()))];
        }

        return $dailyRows;
    }

    private function calculateOutstandingAr(): string
    {
        $currentAssessments = Assessment::with(Assessment::AGING_RELATIONS)->currentOn($this->today)->get();

        return (new ArAgingBuilder($this->today))->build($currentAssessments, collect())['tie_out']['aging_total'];
    }

    private function calculateGovernmentOutstanding(): string
    {
        return (new GovernmentReceivablesBuilder($this->today))->build(null, null)['totals']['outstanding_total'];
    }

    /** @param Collection<int, Payment> $ownPayments */
    private function calculateOpenTotal(Collection $ownPayments): string
    {
        $openPayments = $ownPayments->reject(fn (Payment $payment) => $payment->isBusinessDayClosed());

        return AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts($openPayments->pluck('amount')));
    }
}
