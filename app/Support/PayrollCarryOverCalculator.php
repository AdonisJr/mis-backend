<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollCarriedDay;
use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Corrects the days an earlier approved run paid as scheduled, once their real records are final (MIS-54 "Carry-over"). */
class PayrollCarryOverCalculator
{
    private const MINUTES_PER_HOUR = 60;

    private const WORK_SCALE = 10;

    private const RANGE_REMARK = 'carried over %s to %s';

    public function __construct(private readonly PayrollEmployeeInputs $inputs, private readonly PayrollRunContext $context) {}

    public function apply(PayrollLineDraft $draft): void
    {
        if ($this->inputs->carriedDays->isEmpty()) {
            return;
        }

        $draft->addToCount('carried_days', $this->inputs->carriedDays->count());
        $range = $this->describeRange();
        $carriedList = $this->inputs->listCarriedDays();
        $figures = $this->sumFigures($carriedList);

        foreach ([PayItemType::CODE_BASIC => 'basic', PayItemType::CODE_ABSENCES => 'absences', PayItemType::CODE_TARDINESS => 'tardiness'] as $code => $figureKey) {
            $this->addCorrection($draft, ['code' => $code, 'amount' => $figures[$figureKey], 'range' => $range]);
        }

        $premiumDays = array_map(fn (array $carriedEntry) => $carriedEntry['day'], $carriedList);

        foreach ((new PayrollPremiumCalculator($this->inputs, $this->context))->buildItems($premiumDays) as $premiumItem) {
            $draft->addItem([...$premiumItem, 'source' => PayrollRunItem::SOURCE_CARRY_OVER, 'remarks' => $premiumItem['remarks'].', '.$range]);
        }
    }

    private function describeRange(): string
    {
        $dates = $this->inputs->carriedDays->map(fn ($carried) => $carried->date->toDateString())->sort()->values();

        return sprintf(self::RANGE_REMARK, $dates->first(), $dates->last());
    }

    /**
     * @param  list<array{carried: PayrollCarriedDay, day: PayrollDay}>  $carriedList
     * @return array{basic: BigDecimal, absences: BigDecimal, tardiness: BigDecimal}
     */
    private function sumFigures(array $carriedList): array
    {
        $figures = ['basic' => BigDecimal::zero(), 'absences' => BigDecimal::zero(), 'tardiness' => BigDecimal::zero()];

        foreach ($carriedList as $carriedEntry) {
            $day = $carriedEntry['day'];
            $basicChange = $this->calculateBasicChange($carriedEntry);
            $figures['basic'] = $figures['basic']->plus(BigDecimal::max($basicChange, BigDecimal::zero()));
            $figures['absences'] = $figures['absences']->plus(BigDecimal::max($basicChange->negated(), BigDecimal::zero()));
            $figures['tardiness'] = $figures['tardiness']->plus($day->rate->getHourlyRate()->multipliedBy($day->countTardyMinutes())->dividedBy(self::MINUTES_PER_HOUR, self::WORK_SCALE, RoundingMode::HalfUp));
        }

        return $figures;
    }

    // monthly pay was never assumed per day, so only an absence changes it; daily and hourly pay move by the day's real pay less the assumed pay
    /** @param array{carried: PayrollCarriedDay, day: PayrollDay} $carriedEntry */
    private function calculateBasicChange(array $carriedEntry): BigDecimal
    {
        $day = $carriedEntry['day'];
        $rate = $day->rate;

        if ($rate->getBasis() === PayrollRate::BASIS_MONTHLY) {
            return $rate->getDailyRate()->multipliedBy($day->countAbsentShare())->negated();
        }

        $unitPay = $rate->getBasis() === PayrollRate::BASIS_DAILY ? $rate->getDailyRate() : $rate->getHourlyRate()->multipliedBy($day->countHours());

        return $unitPay->multipliedBy($day->countPaidShare())->minus($carriedEntry['carried']->assumed_amount);
    }

    /** @param array{code: string, amount: BigDecimal, range: string} $correction */
    private function addCorrection(PayrollLineDraft $draft, array $correction): void
    {
        ['code' => $code, 'amount' => $amount, 'range' => $range] = $correction;
        $roundedAmount = $amount->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);

        if ($roundedAmount->isZero()) {
            return;
        }

        $type = $this->context->findType($code);
        $draft->addItem([
            ...PayrollRunContext::describeItemType($type),
            'kind' => $code === PayItemType::CODE_BASIC ? PayrollRunItem::KIND_EARNING : PayrollRunItem::KIND_ATTENDANCE,
            'source' => PayrollRunItem::SOURCE_CARRY_OVER,
            'amount' => AssessmentCalculator::formatMoney($roundedAmount),
            'remarks' => ucfirst($range),
        ]);
    }
}
