<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The earnings a 13th month or final pay run adds to a line draft; it runs no query and no write. */
class PayrollYearEndEarnings
{
    public const THIRTEENTH_REMARK = '13th month %d';

    public function __construct(private readonly PayrollEmployeeInputs $inputs, private readonly PayrollRunContext $context) {}

    public function apply(PayrollLineDraft $draft): void
    {
        $run = $this->context->run;

        if ($run->purpose === PayrollRun::PURPOSE_THIRTEENTH_MONTH) {
            $this->addThirteenthMonth($draft, $run->thirteenth_month_percent);
        }

        if ($run->isFinalPay()) {
            (new PayrollCarryOverCalculator($this->inputs, $this->context))->apply($draft);
            $this->addThirteenthMonth($draft, null);
            $this->addLeaveConversions($draft);
        }
    }

    /**
     * @param  Collection<int, PayrollRunLine>  $yearLines  with their items
     * @return list<array<string, mixed>> the item columns ThirteenthMonthCalculator reads
     */
    public static function buildYearItems(Collection $yearLines): array
    {
        return $yearLines->flatMap(fn ($line) => $line->items)->map(fn (PayrollRunItem $item) => $item->only(ThirteenthMonthCalculator::ITEM_ATTRIBUTES))->values()->all();
    }

    public static function calculateLeaveAmount(string $days, PayrollRate $rate): string
    {
        return AssessmentCalculator::formatMoney(BigDecimal::of($days)->multipliedBy($rate->getDailyRate()));
    }

    private function addThirteenthMonth(PayrollLineDraft $draft, ?int $percent): void
    {
        $calculator = new ThirteenthMonthCalculator([...self::buildYearItems($this->inputs->yearLines), ...$draft->listItems()], (string) $this->context->ceiling->amount);
        $split = $calculator->splitExempt($calculator->calculateDue($percent));
        $remarks = sprintf(self::THIRTEENTH_REMARK, $this->context->run->findPurposeYear());

        foreach ([PayItemType::CODE_THIRTEENTH_MONTH => $split['exempt'], PayItemType::CODE_THIRTEENTH_TAXABLE => $split['taxable']] as $code => $amount) {
            if ($amount->isPositive()) {
                $draft->addItem([
                    ...PayrollRunContext::describeItemType($this->context->findType($code)),
                    'kind' => PayrollRunItem::KIND_EARNING,
                    'source' => PayrollRunItem::SOURCE_COMPUTED,
                    'amount' => AssessmentCalculator::formatMoney($amount),
                    'remarks' => $remarks,
                ]);
            }
        }
    }

    private function addLeaveConversions(PayrollLineDraft $draft): void
    {
        if ($this->inputs->convertibleBalances->isEmpty()) {
            return;
        }

        $rate = $this->inputs->findSeparationRate();

        if ($rate === null) {
            $draft->addBlocker('missing_rate');

            return;
        }

        foreach ($this->inputs->convertibleBalances as $balance) {
            $days = (string) $balance->findAvailable();
            $draft->addItem([
                ...PayrollRunContext::describeItemType($this->context->findType(PayItemType::CODE_LEAVE_CONVERSION)),
                'kind' => PayrollRunItem::KIND_EARNING,
                'source' => PayrollRunItem::SOURCE_COMPUTED,
                'quantity' => $days,
                'unit' => PayrollRunItem::UNIT_DAY,
                'rate' => (string) $rate->getDailyRate(),
                'amount' => self::calculateLeaveAmount($days, $rate),
                'remarks' => $balance->leaveType->name,
            ]);
            $draft->addLeaveConversion(['leave_type_id' => $balance->leave_type_id, 'year' => $balance->year, 'days' => $days]);
        }
    }
}
