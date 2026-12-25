<?php

namespace App\Support;

use App\Models\BenefitEnrollment;
use App\Models\ContributionTiming;
use App\Models\PayItemType;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\StatutoryTableVersion;
use App\Models\TaxExemptionCeiling;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** What every line of one run shares: the period, the cut-off, the statutory tables in force on the pay date, the timings and the pay item types. */
class PayrollRunContext
{
    public const MISSING_TABLE_MESSAGE = 'No %s table is in force on %s.';

    public const MISSING_TYPE_MESSAGE = 'The %s pay item type is missing. Add it again first.';

    public const MISSING_CEILING_MESSAGE = 'No tax exemption ceiling is in force on %s.';

    public const CODE_OVERTIME = 'OVERTIME';

    public const CODE_HOLIDAY_PAY = 'HOLIDAY_PAY';

    public const CODE_NIGHT_DIFF = 'NIGHT_DIFF';

    public const REQUIRED_TYPE_CODES = [PayItemType::CODE_BASIC, PayItemType::CODE_ABSENCES, PayItemType::CODE_TARDINESS, self::CODE_OVERTIME, self::CODE_HOLIDAY_PAY];

    private const CEILING_PURPOSES = [PayrollRun::PURPOSE_THIRTEENTH_MONTH, PayrollRun::PURPOSE_FINAL_PAY];

    private const AGENCY_LABELS = [
        StatutoryTableVersion::AGENCY_SSS => 'SSS',
        StatutoryTableVersion::AGENCY_PHILHEALTH => 'PhilHealth',
        StatutoryTableVersion::AGENCY_PAGIBIG => 'Pag-IBIG',
        StatutoryTableVersion::AGENCY_BIR_WITHHOLDING => 'BIR withholding',
    ];

    public readonly ?PayPeriod $period;

    public readonly ?PayPeriodShare $share;

    public readonly ?CarbonImmutable $asOf;

    public readonly CarbonImmutable $payDate;

    public readonly ?SssCalculator $sss;

    public readonly ?PhilHealthCalculator $philhealth;

    public readonly ?PagIbigCalculator $pagibig;

    public readonly ?WithholdingTaxCalculator $withholding;

    public readonly ?TaxExemptionCeiling $ceiling;

    /** @var array<string, string> contribution => timing */
    public readonly array $timings;

    /** @var Collection<string, PayItemType> */
    public readonly Collection $typesByCode;

    public readonly int $factor;

    public function __construct(public readonly PayrollRun $run)
    {
        $this->period = $run->isRegular() ? $run->payPeriod : null;
        $this->share = $this->period === null ? null : new PayPeriodShare($this->period);
        $this->asOf = $run->findAsOf();
        $this->payDate = CarbonImmutable::instance($run->pay_date);
        $this->sss = SssCalculator::forPayDate($this->payDate);
        $this->philhealth = PhilHealthCalculator::forPayDate($this->payDate);
        $this->pagibig = PagIbigCalculator::forPayDate($this->payDate);
        $this->withholding = WithholdingTaxCalculator::forPayDate($this->payDate);
        $this->timings = ContributionTiming::pluck('timing', 'contribution')->all();
        $this->typesByCode = PayItemType::whereIn('code', [...self::REQUIRED_TYPE_CODES, ...PayItemType::YEAR_END_CODES, PayItemType::CODE_BENEFIT_PREMIUM])->get()->keyBy('code');
        $this->ceiling = $this->isCeilingNeeded() ? TaxExemptionCeiling::findInForce(TaxExemptionCeiling::KEY_THIRTEENTH_MONTH_AND_OTHER_BENEFITS, CarbonImmutable::create($run->findPurposeYear(), 12, 31)) : null;
        $this->factor = (int) config('payroll.factor');
    }

    public function findType(string $code): PayItemType
    {
        return $this->typesByCode->get($code);
    }

    /** @return array<string, mixed> the item columns a pay item type freezes */
    public static function describeItemType(PayItemType $type): array
    {
        return [
            'code' => $type->code,
            'name' => $type->name,
            'pay_item_type_id' => $type->id,
            'account_id' => $type->account_id,
            'taxable' => $type->taxable,
            ...$type->only(PayItemType::FLAG_ATTRIBUTES),
        ];
    }

    /** Throws the 422 the compute, approval and adjustment routes share when a table or a pay item type is missing. */
    public function assertReady(): void
    {
        $missingTables = $this->listMissingAgencies();

        if ($missingTables !== []) {
            throw ValidationException::withMessages(['statutory_tables' => sprintf(self::MISSING_TABLE_MESSAGE, self::AGENCY_LABELS[$missingTables[0]], $this->payDate->toDateString())]);
        }

        $missingCode = $this->findMissingTypeCode();

        if ($missingCode !== null) {
            throw ValidationException::withMessages(['pay_item_types' => sprintf(self::MISSING_TYPE_MESSAGE, $missingCode)]);
        }

        if ($this->isCeilingNeeded() && $this->ceiling === null) {
            throw ValidationException::withMessages(['tax_exemption_ceilings' => sprintf(self::MISSING_CEILING_MESSAGE, CarbonImmutable::create($this->run->findPurposeYear(), 12, 31)->toDateString())]);
        }
    }

    private function isCeilingNeeded(): bool
    {
        return in_array($this->run->purpose, self::CEILING_PURPOSES, true);
    }

    /** @return list<string> the pay item type codes the run needs */
    private function listRequiredTypeCodes(): array
    {
        if ($this->run->isRegular()) {
            return [...self::REQUIRED_TYPE_CODES, ...$this->listBenefitTypeCodes()];
        }

        return match ($this->run->purpose) {
            PayrollRun::PURPOSE_THIRTEENTH_MONTH => PayItemType::THIRTEENTH_MONTH_CODES,
            PayrollRun::PURPOSE_ANNUALIZATION => [PayItemType::CODE_TAX_REFUND],
            PayrollRun::PURPOSE_FINAL_PAY => [...self::REQUIRED_TYPE_CODES, ...PayItemType::YEAR_END_CODES],
            default => [],
        };
    }

    // the premium type is needed only while something can be charged
    /** @return list<string> */
    private function listBenefitTypeCodes(): array
    {
        return BenefitEnrollment::query()->exists() ? [PayItemType::CODE_BENEFIT_PREMIUM] : [];
    }

    /** @return list<string> */
    private function listMissingAgencies(): array
    {
        $calculatorByAgency = [
            StatutoryTableVersion::AGENCY_SSS => $this->sss,
            StatutoryTableVersion::AGENCY_PHILHEALTH => $this->philhealth,
            StatutoryTableVersion::AGENCY_PAGIBIG => $this->pagibig,
            StatutoryTableVersion::AGENCY_BIR_WITHHOLDING => $this->withholding,
        ];
        $requiredAgencies = $this->run->isRegular() ? array_keys($calculatorByAgency) : [StatutoryTableVersion::AGENCY_BIR_WITHHOLDING];

        return array_values(array_filter($requiredAgencies, fn (string $agency) => $calculatorByAgency[$agency] === null));
    }

    private function findMissingTypeCode(): ?string
    {
        foreach ($this->listRequiredTypeCodes() as $code) {
            if (! $this->typesByCode->has($code)) {
                return $code;
            }
        }

        return null;
    }
}
