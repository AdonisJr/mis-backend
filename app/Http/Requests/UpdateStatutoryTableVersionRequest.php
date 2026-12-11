<?php

namespace App\Http\Requests;

use App\Models\StatutoryTableVersion;
use App\Models\WithholdingTaxBracket;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateStatutoryTableVersionRequest extends FormRequest
{
    public const FIRST_BRACKET_MESSAGE = 'The first bracket must start at 0.00.';

    public const BRACKET_GAP_MESSAGE = 'Each bracket must start one centavo after the previous bracket ends.';

    public const OPEN_BRACKET_MESSAGE = 'Only the last bracket may have no upper limit.';

    public const LAST_BRACKET_MESSAGE = 'The last bracket must have no upper limit.';

    public const RANGE_ORDER_MESSAGE = 'The bracket end cannot be below the bracket start.';

    public const MISSING_FREQUENCY_MESSAGE = 'Every pay frequency needs at least one bracket.';

    public const EXCESS_OVER_MESSAGE = 'The excess-over amount cannot be above the bracket start.';

    public const CEILING_MESSAGE = 'The income ceiling must be greater than the income floor.';

    public const FUND_SALARY_MESSAGE = 'The maximum fund salary must be greater than the low salary ceiling.';

    private const ROWS_MAX = 200;

    private const PERCENT_MAX = 100;

    private const CENTAVO = '0.01';

    private const FIRST_BRACKET_START = '0.00';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $headerRules = StoreStatutoryTableVersionRequest::buildHeaderRules();
        $version = $this->findVersion();

        if ($version === null) {
            return [...$headerRules, 'rows' => ['required', 'array']];
        }

        return [
            ...$headerRules,
            'rows' => ['required', 'array', 'list', 'min:1', 'max:'.self::ROWS_MAX, ...$this->buildRowCountRules($version)],
            ...match ($version->agency) {
                StatutoryTableVersion::AGENCY_SSS => $this->buildSssRowRules(),
                StatutoryTableVersion::AGENCY_PHILHEALTH => $this->buildPhilHealthRowRules(),
                StatutoryTableVersion::AGENCY_PAGIBIG => $this->buildPagIbigRowRules(),
                default => $this->buildWithholdingRowRules(),
            },
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectBrokenRows($validator),
        ];
    }

    public function findVersion(): ?StatutoryTableVersion
    {
        return StatutoryTableVersion::find((int) $this->route('id'));
    }

    /**
     * @return array<string, mixed> the header columns; an optional date left out of the body is cleared
     */
    public function buildHeaderAttributes(): array
    {
        return [
            'effective_from' => $this->input('effective_from'),
            'effective_to' => $this->input('effective_to') ?: null,
            'source_circular' => $this->input('source_circular'),
        ];
    }

    /**
     * @return list<array<string, mixed>> the validated rows limited to the row model's fillable keys
     */
    public function buildRowAttributes(): array
    {
        $fillableKeys = $this->findVersion()->rowsRelation()->getRelated()->getFillable();
        $blankRow = array_fill_keys($fillableKeys, null);

        return array_map(fn (array $row) => [...$blankRow, ...Arr::only($row, $fillableKeys)], $this->validated('rows'));
    }

    /**
     * @return list<string>
     */
    private function buildRowCountRules(StatutoryTableVersion $version): array
    {
        $isSingleRowAgency = in_array($version->agency, [StatutoryTableVersion::AGENCY_PHILHEALTH, StatutoryTableVersion::AGENCY_PAGIBIG], true);

        return $isSingleRowAgency ? ['size:1'] : [];
    }

    /**
     * @return list<string>
     */
    private function buildMoneyRules(string $presenceRule): array
    {
        return ['bail', $presenceRule, 'numeric', 'decimal:0,2', 'min:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX];
    }

    /**
     * @return list<string>
     */
    private function buildPercentRules(): array
    {
        return ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.self::PERCENT_MAX];
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function buildSssRowRules(): array
    {
        return [
            'rows.*' => ['array'],
            'rows.*.range_from' => $this->buildMoneyRules('required'),
            'rows.*.range_to' => $this->buildMoneyRules('nullable'),
            'rows.*.msc' => $this->buildMoneyRules('required'),
            'rows.*.ee_share' => $this->buildMoneyRules('required'),
            'rows.*.er_share' => $this->buildMoneyRules('required'),
            'rows.*.ec' => $this->buildMoneyRules('required'),
            'rows.*.mpf_ee' => $this->buildMoneyRules('required'),
            'rows.*.mpf_er' => $this->buildMoneyRules('required'),
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function buildPhilHealthRowRules(): array
    {
        return [
            'rows.*' => ['array'],
            'rows.*.rate_percent' => $this->buildPercentRules(),
            'rows.*.income_floor' => $this->buildMoneyRules('required'),
            'rows.*.income_ceiling' => $this->buildMoneyRules('required'),
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function buildPagIbigRowRules(): array
    {
        return [
            'rows.*' => ['array'],
            'rows.*.low_salary_ceiling' => $this->buildMoneyRules('required'),
            'rows.*.ee_low_rate_percent' => $this->buildPercentRules(),
            'rows.*.ee_rate_percent' => $this->buildPercentRules(),
            'rows.*.er_rate_percent' => $this->buildPercentRules(),
            'rows.*.max_fund_salary' => $this->buildMoneyRules('required'),
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function buildWithholdingRowRules(): array
    {
        return [
            'rows.*' => ['array'],
            'rows.*.frequency' => ['required', 'string', Rule::in(WithholdingTaxBracket::FREQUENCIES)],
            'rows.*.range_from' => $this->buildMoneyRules('required'),
            'rows.*.range_to' => $this->buildMoneyRules('nullable'),
            'rows.*.base_tax' => $this->buildMoneyRules('required'),
            'rows.*.rate_percent' => $this->buildPercentRules(),
            'rows.*.excess_over' => $this->buildMoneyRules('required'),
        ];
    }

    private function rejectBrokenRows(Validator $validator): void
    {
        $version = $this->findVersion();

        if ($validator->errors()->isNotEmpty() || $version === null) {
            return;
        }

        $submittedRows = $this->input('rows');

        match ($version->agency) {
            StatutoryTableVersion::AGENCY_SSS => $this->rejectBrokenBrackets($validator, $submittedRows),
            StatutoryTableVersion::AGENCY_PHILHEALTH => $this->rejectCeilingNotAboveFloor($validator),
            StatutoryTableVersion::AGENCY_PAGIBIG => $this->rejectFundSalaryNotAboveLowCeiling($validator),
            default => $this->rejectBrokenWithholdingRows($validator, $submittedRows),
        };

        $this->rejectOverlap($validator, $version);
    }

    private function rejectOverlap(Validator $validator, StatutoryTableVersion $version): void
    {
        $candidateVersion = clone $version;
        $candidateVersion->forceFill($this->buildHeaderAttributes());

        if ($candidateVersion->findOverlappingVersion() === null) {
            return;
        }

        $validator->errors()->add('effective_from', StoreStatutoryTableVersionRequest::OVERLAP_MESSAGE);
    }

    /**
     * @param  array<int, array<string, mixed>>  $indexedRows  the bracket rows keyed by their index in the submitted list
     */
    private function rejectBrokenBrackets(Validator $validator, array $indexedRows): void
    {
        $lastIndex = array_key_last($indexedRows);
        $previousRow = null;

        foreach ($indexedRows as $rowIndex => $row) {
            $startMessage = $this->findBracketStartMessage($row, $previousRow);
            $endMessage = $this->findBracketEndMessage($row, $rowIndex === $lastIndex);
            $previousRow = $row;

            if ($startMessage !== null) {
                $validator->errors()->add('rows.'.$rowIndex.'.range_from', $startMessage);
            }

            if ($endMessage !== null) {
                $validator->errors()->add('rows.'.$rowIndex.'.range_to', $endMessage);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $previousRow
     */
    private function findBracketStartMessage(array $row, ?array $previousRow): ?string
    {
        $rowStart = BigDecimal::of((string) $row['range_from']);

        if ($previousRow === null) {
            return $rowStart->isEqualTo(self::FIRST_BRACKET_START) ? null : self::FIRST_BRACKET_MESSAGE;
        }

        $previousEnd = $previousRow['range_to'] ?? null;

        // an open previous bracket is reported on its own range_to
        if ($previousEnd === null) {
            return null;
        }

        return $rowStart->isEqualTo(BigDecimal::of((string) $previousEnd)->plus(self::CENTAVO)) ? null : self::BRACKET_GAP_MESSAGE;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function findBracketEndMessage(array $row, bool $isLastRow): ?string
    {
        $rowEnd = $row['range_to'] ?? null;

        if ($rowEnd === null) {
            return $isLastRow ? null : self::OPEN_BRACKET_MESSAGE;
        }

        if ($isLastRow) {
            return self::LAST_BRACKET_MESSAGE;
        }

        return BigDecimal::of((string) $rowEnd)->isLessThan((string) $row['range_from']) ? self::RANGE_ORDER_MESSAGE : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $submittedRows
     */
    private function rejectBrokenWithholdingRows(Validator $validator, array $submittedRows): void
    {
        $isMissingFrequency = false;

        foreach (WithholdingTaxBracket::FREQUENCIES as $frequency) {
            $frequencyRows = array_filter($submittedRows, fn (array $row) => $row['frequency'] === $frequency);
            $isMissingFrequency = $isMissingFrequency || $frequencyRows === [];
            $this->rejectBrokenBrackets($validator, $frequencyRows);
        }

        if ($isMissingFrequency) {
            $validator->errors()->add('rows', self::MISSING_FREQUENCY_MESSAGE);
        }

        $this->rejectExcessAboveStart($validator, $submittedRows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $submittedRows
     */
    private function rejectExcessAboveStart(Validator $validator, array $submittedRows): void
    {
        foreach ($submittedRows as $rowIndex => $row) {
            if (BigDecimal::of((string) $row['excess_over'])->isGreaterThan((string) $row['range_from'])) {
                $validator->errors()->add('rows.'.$rowIndex.'.excess_over', self::EXCESS_OVER_MESSAGE);
            }
        }
    }

    private function rejectCeilingNotAboveFloor(Validator $validator): void
    {
        $rate = $this->input('rows.0');

        if (BigDecimal::of((string) $rate['income_ceiling'])->isGreaterThan((string) $rate['income_floor'])) {
            return;
        }

        $validator->errors()->add('rows.0.income_ceiling', self::CEILING_MESSAGE);
    }

    private function rejectFundSalaryNotAboveLowCeiling(Validator $validator): void
    {
        $rate = $this->input('rows.0');

        if (BigDecimal::of((string) $rate['max_fund_salary'])->isGreaterThan((string) $rate['low_salary_ceiling'])) {
            return;
        }

        $validator->errors()->add('rows.0.max_fund_salary', self::FUND_SALARY_MESSAGE);
    }
}
