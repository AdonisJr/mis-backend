<?php

namespace App\Support;

use App\Models\EmployerProfile;

/** The 1604-C alphalist schedules of a tax year: the 2316 rows grouped by schedule. */
class AlphalistBuilder
{
    public const SCHEDULE_LABELS = [
        Bir2316Builder::SCHEDULE_SEPARATED => 'Employees separated during the year',
        Bir2316Builder::SCHEDULE_MINIMUM_WAGE => 'Minimum wage earners',
        Bir2316Builder::SCHEDULE_WITH_PREVIOUS => 'Employees with previous employer(s) within the year',
        Bir2316Builder::SCHEDULE_WITHOUT_PREVIOUS => 'Employees with no previous employer within the year',
    ];

    private const TOTAL_KEYS = ['gross_compensation', 'total_non_taxable', 'taxable_compensation', 'tax_withheld'];

    public function __construct(private readonly int $year) {}

    /** @return array<string, mixed> */
    public function build(bool $isDetailed): array
    {
        $rows = (new Bir2316Builder($this->year, null))->buildRows();
        $rowsBySchedule = collect($rows)->groupBy('schedule');
        $schedules = [];

        foreach (array_keys(self::SCHEDULE_LABELS) as $key) {
            $schedules[] = $this->buildSchedule($key, $rowsBySchedule->get($key, collect())->all());
        }

        return [
            'year' => $this->year,
            'employer' => EmployerProfile::findCurrent()->describeHeader(),
            'schedules' => $isDetailed ? $schedules : array_map(fn (array $schedule) => [...$schedule, 'employees' => null], $schedules),
            'totals' => ['employee_count' => count($rows), ...$this->sumTotals($rows)],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function buildSchedule(string $key, array $rows): array
    {
        return [
            'key' => $key,
            'label' => self::SCHEDULE_LABELS[$key],
            'employee_count' => count($rows),
            'employees' => $rows,
            'totals' => $this->sumTotals($rows),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function sumTotals(array $rows): array
    {
        $presentRows = array_column($rows, 'present');

        return array_combine(
            self::TOTAL_KEYS,
            array_map(fn (string $key) => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts(array_column($presentRows, $key))), self::TOTAL_KEYS),
        );
    }
}
