<?php

namespace App\Support;

use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Overtime, rest day and holiday premiums, from the approved overtime minutes of the days up to the cut-off. */
class PayrollPremiumCalculator
{
    private const MINUTES_PER_HOUR = 60;

    private const PERCENT_BASE = 100;

    private const WORK_SCALE = 10;

    private const CLASS_LABELS = [
        PayrollDay::CLASS_ORDINARY => 'Ordinary overtime',
        PayrollDay::CLASS_REST_DAY => 'Rest day',
        PayrollDay::CLASS_SPECIAL => 'Special holiday',
        PayrollDay::CLASS_SPECIAL_REST_DAY => 'Special holiday on a rest day',
        PayrollDay::CLASS_REGULAR_HOLIDAY => 'Regular holiday',
        PayrollDay::CLASS_REGULAR_HOLIDAY_REST_DAY => 'Regular holiday on a rest day',
    ];

    private const OVERTIME_CODE_CLASSES = [PayrollDay::CLASS_ORDINARY, PayrollDay::CLASS_REST_DAY];

    /** @var array<string, array<string, mixed>> the premium groups of the days being summed, keyed by class and percent */
    private array $groups = [];

    public function __construct(private readonly PayrollEmployeeInputs $inputs, private readonly PayrollRunContext $context) {}

    public function apply(PayrollLineDraft $draft): void
    {
        foreach ($this->buildItems($this->inputs->listPeriodDays($this->context)) as $premiumItem) {
            $draft->addItem($premiumItem);
        }
    }

    /**
     * @param  iterable<PayrollDay>  $days
     * @return list<array<string, mixed>> one item per class and percent
     */
    public function buildItems(iterable $days): array
    {
        $this->groups = [];

        foreach ($days as $day) {
            $class = $day->rate === null ? null : $day->findPremiumClass();

            if ($class !== null) {
                $this->addDayToGroups($day, $class);
            }
        }

        return array_values(array_map(fn (array $group) => $this->buildItem($group), $this->groups));
    }

    private function addDayToGroups(PayrollDay $day, string $class): void
    {
        $percents = config('payroll.premium_percents.'.$class);
        $minutes = $day->countOvertimeMinutes();
        $firstMinutes = min($minutes, (int) config('payroll.hours_per_day') * self::MINUTES_PER_HOUR);
        $firstPercent = $percents['regular'] - ($day->isBasePaid() ? self::PERCENT_BASE : 0);

        foreach ([[$firstPercent, $firstMinutes], [$percents['overtime'], $minutes - $firstMinutes]] as [$percent, $classMinutes]) {
            if ($percent > 0 && $classMinutes > 0) {
                $this->addMinutes($day, [$class, $percent, $classMinutes]);
            }
        }
    }

    /** @param array{0: string, 1: int, 2: int} $slice the class, the percent and the minutes paid at it */
    private function addMinutes(PayrollDay $day, array $slice): void
    {
        [$class, $percent, $minutes] = $slice;
        $key = $class.'|'.$percent;
        $hourlyRate = $day->rate->getHourlyRate();
        $this->groups[$key] ??= ['class' => $class, 'percent' => $percent, 'minutes' => 0, 'amount' => BigDecimal::zero(), 'hourly_rate' => $hourlyRate];
        $this->groups[$key]['minutes'] += $minutes;
        $this->groups[$key]['amount'] = $this->groups[$key]['amount']->plus(
            $hourlyRate->multipliedBy($minutes)->multipliedBy($percent)->dividedBy(self::MINUTES_PER_HOUR * self::PERCENT_BASE, self::WORK_SCALE, RoundingMode::HalfUp),
        );
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function buildItem(array $group): array
    {
        $code = in_array($group['class'], self::OVERTIME_CODE_CLASSES, true) ? PayrollRunContext::CODE_OVERTIME : PayrollRunContext::CODE_HOLIDAY_PAY;
        $hours = BigDecimal::of($group['minutes'])->dividedBy(self::MINUTES_PER_HOUR, 2, RoundingMode::HalfUp);

        return [
            ...PayrollRunContext::describeItemType($this->context->findType($code)),
            'kind' => PayrollRunItem::KIND_EARNING,
            'source' => PayrollRunItem::SOURCE_COMPUTED,
            'quantity' => (string) $hours,
            'unit' => PayrollRunItem::UNIT_HOUR,
            'rate' => (string) $group['hourly_rate']->multipliedBy($group['percent'])->dividedBy(self::PERCENT_BASE, PayrollRate::RATE_SCALE, RoundingMode::HalfUp),
            'amount' => AssessmentCalculator::formatMoney($group['amount']),
            'remarks' => self::CLASS_LABELS[$group['class']].' '.$group['percent'].'%',
        ];
    }
}
