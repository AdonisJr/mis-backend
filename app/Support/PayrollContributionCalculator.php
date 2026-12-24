<?php

namespace App\Support;

use App\Models\ContributionTiming;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** SSS, PhilHealth and Pag-IBIG shares of a regular line, taken by the agency's timing and trued up on the last run of the month. */
class PayrollContributionCalculator
{
    public const CODE_SSS_EE = 'SSS_EE';

    public const CODE_SSS_MPF_EE = 'SSS_MPF_EE';

    public const CODE_SSS_ER = 'SSS_ER';

    public const CODE_SSS_MPF_ER = 'SSS_MPF_ER';

    public const CODE_SSS_EC = 'SSS_EC';

    public const CODE_PHILHEALTH_EE = 'PHILHEALTH_EE';

    public const CODE_PHILHEALTH_ER = 'PHILHEALTH_ER';

    public const CODE_PAGIBIG_EE = 'PAGIBIG_EE';

    public const CODE_PAGIBIG_ER = 'PAGIBIG_ER';

    public const SSS_CODES = [self::CODE_SSS_EE, self::CODE_SSS_MPF_EE, self::CODE_SSS_ER, self::CODE_SSS_MPF_ER, self::CODE_SSS_EC];

    public const PHILHEALTH_CODES = [self::CODE_PHILHEALTH_EE, self::CODE_PHILHEALTH_ER];

    public const PAGIBIG_CODES = [self::CODE_PAGIBIG_EE, self::CODE_PAGIBIG_ER];

    public const CONTRIBUTION_CODES = [...self::SSS_CODES, ...self::PHILHEALTH_CODES, ...self::PAGIBIG_CODES];

    private const AGENCIES = [
        'sss' => [
            'flag' => 'is_sss_base',
            'version' => 'sss_version_id',
            'label' => 'SSS',
            'shares' => [
                ['kind' => PayrollRunItem::KIND_EMPLOYEE_SHARE, 'code' => self::CODE_SSS_EE, 'key' => 'ee_share', 'name' => 'SSS employee share'],
                ['kind' => PayrollRunItem::KIND_EMPLOYEE_SHARE, 'code' => self::CODE_SSS_MPF_EE, 'key' => 'mpf_ee', 'name' => 'SSS MPF employee share'],
                ['kind' => PayrollRunItem::KIND_EMPLOYER_SHARE, 'code' => self::CODE_SSS_ER, 'key' => 'er_share', 'name' => 'SSS employer share'],
                ['kind' => PayrollRunItem::KIND_EMPLOYER_SHARE, 'code' => self::CODE_SSS_MPF_ER, 'key' => 'mpf_er', 'name' => 'SSS MPF employer share'],
                ['kind' => PayrollRunItem::KIND_EMPLOYER_SHARE, 'code' => self::CODE_SSS_EC, 'key' => 'ec', 'name' => 'SSS EC'],
            ],
        ],
        'philhealth' => [
            'flag' => 'is_philhealth_base',
            'version' => 'philhealth_version_id',
            'label' => 'PhilHealth',
            'shares' => [
                ['kind' => PayrollRunItem::KIND_EMPLOYEE_SHARE, 'code' => self::CODE_PHILHEALTH_EE, 'key' => 'ee_share', 'name' => 'PhilHealth employee share'],
                ['kind' => PayrollRunItem::KIND_EMPLOYER_SHARE, 'code' => self::CODE_PHILHEALTH_ER, 'key' => 'er_share', 'name' => 'PhilHealth employer share'],
            ],
        ],
        'pagibig' => [
            'flag' => 'is_pagibig_base',
            'version' => 'pagibig_version_id',
            'label' => 'Pag-IBIG',
            'shares' => [
                ['kind' => PayrollRunItem::KIND_EMPLOYEE_SHARE, 'code' => self::CODE_PAGIBIG_EE, 'key' => 'ee_share', 'name' => 'Pag-IBIG employee share'],
                ['kind' => PayrollRunItem::KIND_EMPLOYER_SHARE, 'code' => self::CODE_PAGIBIG_ER, 'key' => 'er_share', 'name' => 'Pag-IBIG employer share'],
            ],
        ],
    ];

    public function __construct(private readonly PayrollEmployeeInputs $inputs, private readonly PayrollRunContext $context) {}

    public function apply(PayrollLineDraft $draft): void
    {
        $draft->setAttribute('contribution_timings', array_intersect_key($this->context->timings, array_flip(ContributionTiming::CONTRIBUTIONS)));

        foreach (self::AGENCIES as $agency => $definition) {
            $calculator = $this->context->{$agency};
            $draft->setAttribute($definition['version'], $calculator->getVersionId());
            $this->addShareItems($draft, $agency);
        }
    }

    /** @return array<string, BigDecimal> the share of each share key that the line takes */
    private function calculateScheduled(PayrollLineDraft $draft, string $agency): array
    {
        $timing = $this->context->timings[$agency] ?? ContributionTiming::TIMING_SECOND;

        // a line with no payable date has no rate to take a share from
        if ($draft->getAttribute('pay_basis') === null) {
            return [];
        }

        $isFirstTaken = $timing === ContributionTiming::TIMING_FIRST && $this->context->period->cutoff_index === 1;

        if (! $isFirstTaken && $timing !== ContributionTiming::TIMING_SPLIT) {
            return [];
        }

        $rate = new PayrollRate($draft->getAttribute('pay_basis'), (string) $draft->getAttribute('rate'));
        $monthlyShares = $this->context->{$agency}->calculate((string) $rate->calculateMonthlyEquivalent());
        $periodCount = $this->context->share->countMonthPeriods();
        $divisor = $timing === ContributionTiming::TIMING_SPLIT ? $periodCount : 1;

        return array_map(
            fn (string $share) => BigDecimal::of($share)->dividedBy($divisor, AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp),
            array_intersect_key($monthlyShares, array_flip(array_column(self::AGENCIES[$agency]['shares'], 'key'))),
        );
    }

    /** @return array<string, BigDecimal> */
    private function calculateTrueUp(PayrollLineDraft $draft, string $agency): array
    {
        $base = $draft->sumBase(self::AGENCIES[$agency]['flag'])->plus($this->sumMonthBase(self::AGENCIES[$agency]['flag']));
        $monthlyShares = $base->isPositive() ? $this->context->{$agency}->calculate((string) $base) : [];
        $dueShares = [];

        foreach (self::AGENCIES[$agency]['shares'] as $share) {
            $dueShares[$share['key']] = BigDecimal::of($monthlyShares[$share['key']] ?? '0')->minus($this->sumTaken($share['code']));
        }

        return $dueShares;
    }

    // the line closes the month when it is the month's last period or the employee leaves in it
    private function isLastRun(): bool
    {
        $separationDate = $this->inputs->employee->separation_date;
        $isSeparating = $separationDate !== null && $separationDate->toDateString() <= $this->context->period->end_date->toDateString();

        return $isSeparating || $this->context->share->isLastOfMonth();
    }

    private function sumMonthBase(string $flagAttribute): BigDecimal
    {
        $base = BigDecimal::zero();

        $flaggedItems = $this->inputs->monthLines
            ->flatMap(fn (PayrollRunLine $line) => $line->items)
            ->filter(fn (PayrollRunItem $item) => $item->{$flagAttribute} && $item->source !== PayrollRunItem::SOURCE_DEFERRED);

        foreach ($flaggedItems as $item) {
            $base = $item->kind === PayrollRunItem::KIND_EARNING
                ? $base->plus($item->amount)
                : $base->minus(BigDecimal::of($item->amount)->plus($item->deferred_amount));
        }

        return $base;
    }

    private function sumTaken(string $code): BigDecimal
    {
        $taken = BigDecimal::zero();

        foreach ($this->inputs->monthLines as $line) {
            $taken = $line->items->where('code', $code)->reduce(fn (BigDecimal $total, PayrollRunItem $item) => $total->plus($item->amount), $taken);
        }

        return $taken;
    }

    /** @param array<string, BigDecimal> $dueShares */
    private function addShareItems(PayrollLineDraft $draft, string $agency): void
    {
        $dueShares = $this->isLastRun() ? $this->calculateTrueUp($draft, $agency) : $this->calculateScheduled($draft, $agency);

        foreach (self::AGENCIES[$agency]['shares'] as $share) {
            $amount = ($dueShares[$share['key']] ?? BigDecimal::zero())->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);

            if ($amount->isZero()) {
                continue;
            }

            $draft->addItem([
                'kind' => $share['kind'],
                'source' => PayrollRunItem::SOURCE_STATUTORY,
                'code' => $share['code'],
                'name' => $share['name'],
                'amount' => AssessmentCalculator::formatMoney($amount),
                'statutory_table_version_id' => $this->context->{$agency}->getVersionId(),
            ]);
        }
    }
}
