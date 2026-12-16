<?php

namespace App\Support;

use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The register of a run, built from its stored lines and items only, so a later rename or rate change never moves it. */
class PayrollRegisterBuilder
{
    public function __construct(private readonly PayrollRun $run) {}

    /**
     * @return array{columns: list<array{key: string, kind: string, code: string, name: string}>, rows: list<array<string, mixed>>, department_totals: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function build(): array
    {
        $lines = $this->run->lines()
            ->with('items')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
        $columns = $this->listColumns($lines);
        $columnKeys = array_column($columns, 'key');

        return [
            'columns' => $columns,
            'rows' => $lines->map(fn (PayrollRunLine $line) => $this->buildRow($line, $columnKeys))->all(),
            'department_totals' => $this->buildDepartmentTotals($lines, $columnKeys),
            'totals' => ['employee_count' => $lines->count(), ...$this->summarise($lines, $columnKeys)],
        ];
    }

    /**
     * @param  Collection<int, PayrollRunLine>  $lines
     * @return list<array{key: string, kind: string, code: string, name: string}>
     */
    private function listColumns(Collection $lines): array
    {
        $columns = [];

        foreach ($lines->flatMap(fn (PayrollRunLine $line) => $line->items)->sortBy('id') as $item) {
            $columns[self::buildKey($item)] ??= ['key' => self::buildKey($item), 'kind' => $item->kind, 'code' => $item->code, 'name' => $item->name];
        }

        $kindOrder = array_flip(PayrollRunItem::KINDS);
        usort($columns, fn (array $first, array $second) => [$kindOrder[$first['kind']], $first['code']] <=> [$kindOrder[$second['kind']], $second['code']]);

        return $columns;
    }

    private static function buildKey(PayrollRunItem $item): string
    {
        return $item->kind.':'.$item->code;
    }

    /**
     * @param  list<string>  $columnKeys
     * @return array<string, mixed>
     */
    private function buildRow(PayrollRunLine $line, array $columnKeys): array
    {
        return [
            'line_id' => $line->id,
            'employee' => $line,
            ...$this->summarise(collect([$line]), $columnKeys),
        ];
    }

    /**
     * @param  Collection<int, PayrollRunLine>  $lines
     * @param  list<string>  $columnKeys
     * @return list<array<string, mixed>>
     */
    private function buildDepartmentTotals(Collection $lines, array $columnKeys): array
    {
        $groups = $lines->groupBy(fn (PayrollRunLine $line) => $line->department_id ?? 'none');

        return $groups
            // lines without a department come last
            ->sortBy(fn (Collection $group) => [$group->first()->department_id === null ? 1 : 0, $group->first()->department_name])
            ->map(fn (Collection $group) => [
                'department' => $group->first()->department_id === null ? null : ['id' => $group->first()->department_id, 'name' => $group->first()->department_name],
                'employee_count' => $group->count(),
                ...$this->summarise($group, $columnKeys),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PayrollRunLine>  $lines
     * @param  list<string>  $columnKeys
     * @return array<string, mixed> the item amounts per column and the line totals
     */
    private function summarise(Collection $lines, array $columnKeys): array
    {
        $amounts = array_fill_keys($columnKeys, BigDecimal::zero());

        foreach ($lines->flatMap(fn (PayrollRunLine $line) => $line->items) as $item) {
            $amounts[self::buildKey($item)] = $amounts[self::buildKey($item)]->plus($item->amount);
        }

        $totals = [];

        foreach (PayrollRun::TOTAL_ATTRIBUTES as $attribute) {
            $totals[$attribute] = AssessmentCalculator::formatMoney($lines->reduce(fn (BigDecimal $total, PayrollRunLine $line) => $total->plus($line->{$attribute}), BigDecimal::zero()));
        }

        return ['amounts' => (object) array_map(fn (BigDecimal $amount) => AssessmentCalculator::formatMoney($amount), $amounts), ...$totals];
    }
}
