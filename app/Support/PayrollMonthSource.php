<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployerProfile;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The posted runs of one month, with their lines and employees: the one source of every monthly government report. */
class PayrollMonthSource
{
    private const MONTH_KEY_FORMAT = '%04d-%02d';

    private const MONTH_START_FORMAT = '%04d-%02d-01';

    /** @var Collection<int, int>|null */
    private ?Collection $runIds = null;

    /** @var Collection<int, PayrollRunLine>|null */
    private ?Collection $lines = null;

    public function __construct(private readonly int $year, private readonly int $month) {}

    public function getMonthKey(): string
    {
        return sprintf(self::MONTH_KEY_FORMAT, $this->year, $this->month);
    }

    /** @return Collection<int, int> */
    public function listRunIds(): Collection
    {
        return $this->runIds ??= PayrollRun::query()
            ->postedInMonth(sprintf(self::MONTH_START_FORMAT, $this->year, $this->month))
            ->orderBy('payroll_runs.id')
            ->pluck('payroll_runs.id');
    }

    /** @return Collection<int, PayrollRunLine> */
    public function loadLines(): Collection
    {
        return $this->lines ??= PayrollRunLine::query()
            ->with('items')
            ->whereIn('payroll_run_id', $this->listRunIds())
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, Employee> keyed by id, in the report order */
    public function loadEmployees(): Collection
    {
        return Employee::query()
            ->whereKey($this->loadLines()->pluck('employee_id')->unique()->values())
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get()
            ->keyBy('id');
    }

    /** @return array{month: string, run_count: int, employer: array<string, mixed>} */
    public function describeHeader(): array
    {
        return ['month' => $this->getMonthKey(), 'run_count' => $this->listRunIds()->count(), 'employer' => EmployerProfile::findCurrent()->describeHeader()];
    }

    // earnings add and attendance and deductions subtract in full, a deferred carry-over item is skipped; never below zero
    /** @param Collection<int, PayrollRunLine> $lines */
    public static function sumFlaggedBase(Collection $lines, string $flagAttribute): BigDecimal
    {
        $base = BigDecimal::zero();
        $flaggedItems = $lines
            ->flatMap(fn (PayrollRunLine $line) => $line->items)
            ->filter(fn (PayrollRunItem $item) => $item->{$flagAttribute} && $item->source !== PayrollRunItem::SOURCE_DEFERRED);

        foreach ($flaggedItems as $item) {
            $base = $item->kind === PayrollRunItem::KIND_EARNING
                ? $base->plus($item->amount)
                : $base->minus(BigDecimal::of($item->amount)->plus($item->deferred_amount));
        }

        return BigDecimal::max($base, BigDecimal::zero());
    }

    /**
     * @param  Collection<int, PayrollRunLine>  $lines
     * @param  list<string>  $codes
     * @return array<string, BigDecimal> every code, zero when there is no item
     */
    public static function sumAmountsByCode(Collection $lines, array $codes): array
    {
        $sums = array_fill_keys($codes, BigDecimal::zero());

        foreach ($lines->flatMap(fn (PayrollRunLine $line) => $line->items) as $item) {
            if (! array_key_exists($item->code, $sums)) {
                continue;
            }

            $sums[$item->code] = $sums[$item->code]->plus($item->amount);
        }

        return $sums;
    }
}
