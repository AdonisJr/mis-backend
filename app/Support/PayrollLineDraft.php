<?php

namespace App\Support;

use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;

/** One employee's line and items while they are computed: pure data, no query and no write. */
class PayrollLineDraft
{
    // the line columns a fingerprint leaves out: names, number and department can change without changing any pay figure
    private const FINGERPRINT_SKIPPED = ['employee_no', 'last_name', 'first_name', 'department_id', 'department_name', 'fingerprint'];

    private const ITEM_DEFAULTS = [
        'kind' => null, 'source' => null, 'code' => null, 'name' => null,
        'pay_item_type_id' => null, 'account_id' => null, 'taxable' => null,
        'is_thirteenth_month_basic' => false, 'is_sss_base' => false, 'is_philhealth_base' => false, 'is_pagibig_base' => false,
        'quantity' => null, 'unit' => null, 'rate' => null, 'amount' => '0.00', 'deferred_amount' => '0.00',
        'employee_recurring_item_id' => null, 'employee_loan_id' => null, 'statutory_table_version_id' => null, 'remarks' => null,
    ];

    private const COUNT_STATS = [
        'scheduled_days', 'days_worked', 'holidays', 'missing_out_days', 'assumed_days', 'carried_days',
        'late_minutes', 'undertime_minutes', 'overtime_minutes',
    ];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var list<string> */
    private array $blockers = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<array<string, mixed>> */
    private array $carriedRows = [];

    /** @var array<string, mixed> */
    private array $attributes;

    /** @var array<string, string>|null the annual tax figures of an annualizing line; outside the fingerprint, the items carry the tax */
    private ?array $annualization = null;

    /** @var list<array{leave_type_id: int, year: int, days: string}> */
    private array $leaveConversions = [];

    public function __construct(PayrollEmployeeInputs $inputs, PayrollRunContext $context)
    {
        $employee = $inputs->employee;
        $this->attributes = [
            'employee_id' => $employee->id,
            'employee_no' => $employee->employee_no,
            'last_name' => $employee->last_name,
            'first_name' => $employee->first_name,
            'department_id' => $employee->department_id,
            'department_name' => $employee->department?->name,
            'pay_basis' => null,
            'pay_frequency' => $inputs->paySchedule?->frequency,
            'rate' => null,
            'factor' => $context->factor,
            'daily_rate' => null,
            'hourly_rate' => null,
            'is_minimum_wage_earner' => (bool) $employee->is_minimum_wage_earner,
            ...array_fill_keys(self::COUNT_STATS, 0),
            'days_absent' => '0.0',
            'paid_leave_days' => '0.0',
            'sss_version_id' => null,
            'philhealth_version_id' => null,
            'pagibig_version_id' => null,
            'withholding_version_id' => null,
            'contribution_timings' => null,
            'taxable_pay' => '0.00',
        ];
    }

    public function setAttribute(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function getAttribute(string $name): mixed
    {
        return $this->attributes[$name];
    }

    /** @param array<string, string> $figures */
    public function setAnnualization(array $figures): void
    {
        $this->annualization = $figures;
    }

    /** @return array<string, string>|null */
    public function findAnnualization(): ?array
    {
        return $this->annualization;
    }

    /** @param array{leave_type_id: int, year: int, days: string} $conversion */
    public function addLeaveConversion(array $conversion): void
    {
        $this->leaveConversions[] = $conversion;
    }

    /** @return list<array{leave_type_id: int, year: int, days: string}> */
    public function listLeaveConversions(): array
    {
        return $this->leaveConversions;
    }

    public function addToCount(string $name, int $amount): void
    {
        $this->attributes[$name] += $amount;
    }

    /** @param array<string, mixed> $item */
    public function addItem(array $item): void
    {
        $this->items[] = [...self::ITEM_DEFAULTS, ...$item];
    }

    // the collector splits a deduction claim into what the pay covers and what is deferred
    /** @param array{amount: string, deferred_amount: string} $amounts */
    public function setItemAmounts(int $index, array $amounts): void
    {
        $this->items[$index] = [...$this->items[$index], ...$amounts];
    }

    /** @param array{date: string, pay_basis: string, daily_rate: string, hourly_rate: string, assumed_amount: string} $carriedRow a payable date after the cut-off, paid as scheduled */
    public function addCarriedRow(array $carriedRow): void
    {
        $this->carriedRows[] = $carriedRow;
    }

    /** @return list<array<string, mixed>> */
    public function listCarriedRows(): array
    {
        return $this->carriedRows;
    }

    public function addBlocker(string $code): void
    {
        if (! in_array($code, $this->blockers, true)) {
            $this->blockers[] = $code;
        }
    }

    public function addWarning(string $code): void
    {
        if (! in_array($code, $this->warnings, true)) {
            $this->warnings[] = $code;
        }
    }

    public function isBlocked(): bool
    {
        return $this->blockers !== [];
    }

    /** @return list<array<string, mixed>> */
    public function listItems(): array
    {
        return $this->items;
    }

    /** the base of a contribution: flagged earnings less flagged attendance and deductions, each in full before any deferral */
    public function sumBase(string $flagAttribute): BigDecimal
    {
        $base = BigDecimal::zero();

        foreach ($this->items as $item) {
            if (! $item[$flagAttribute] || $item['source'] === PayrollRunItem::SOURCE_DEFERRED) {
                continue;
            }

            $base = $item['kind'] === PayrollRunItem::KIND_EARNING
                ? $base->plus($item['amount'])
                : $base->minus(BigDecimal::of($item['amount'])->plus($item['deferred_amount']));
        }

        return $base;
    }

    /** @return array<string, mixed> the line columns, totals included */
    public function buildLineAttributes(): array
    {
        $lineAttributes = [
            ...$this->attributes,
            ...$this->buildTotals(),
            'warnings' => $this->warnings,
            'blockers' => $this->blockers,
            'is_blocked' => $this->isBlocked(),
        ];

        return [...$lineAttributes, 'fingerprint' => $this->buildFingerprint($lineAttributes)];
    }

    /** @param array<string, mixed> $lineAttributes */
    private function buildFingerprint(array $lineAttributes): string
    {
        $lineFigures = array_diff_key($lineAttributes, array_flip(self::FINGERPRINT_SKIPPED));
        $itemFigures = array_map(fn (array $item) => array_diff_key($item, ['name' => true]), $this->items);

        return hash('sha256', json_encode([$lineFigures, $itemFigures], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function buildTotals(): array
    {
        $gross = $this->sumAmounts([PayrollRunItem::KIND_EARNING])->minus($this->sumAmounts([PayrollRunItem::KIND_ATTENDANCE]));
        $shares = $this->sumAmounts([PayrollRunItem::KIND_EMPLOYEE_SHARE]);
        $tax = $this->sumAmounts([PayrollRunItem::KIND_TAX]);
        $deductions = $this->sumAmounts([PayrollRunItem::KIND_DEDUCTION]);
        $deferred = array_reduce($this->items, fn (BigDecimal $total, array $item) => $total->plus($item['deferred_amount']), BigDecimal::zero());
        $totals = [
            'gross_pay' => $gross,
            'employee_shares' => $shares,
            'withholding_tax' => $tax,
            'deductions' => $deductions,
            'deferred' => $deferred,
            'net_pay' => $gross->minus($shares)->minus($tax)->minus($deductions),
            'employer_shares' => $this->sumAmounts([PayrollRunItem::KIND_EMPLOYER_SHARE, PayrollRunItem::KIND_EMPLOYER_COST]),
        ];

        return array_map(fn (BigDecimal $total) => AssessmentCalculator::formatMoney($total), $totals);
    }

    /** @param list<string> $kinds */
    private function sumAmounts(array $kinds): BigDecimal
    {
        return array_reduce(
            array_filter($this->items, fn (array $item) => in_array($item['kind'], $kinds, true)),
            fn (BigDecimal $total, array $item) => $total->plus($item['amount']),
            BigDecimal::zero(),
        );
    }
}
