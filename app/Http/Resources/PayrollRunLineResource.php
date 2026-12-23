<?php

namespace App\Http\Resources;

use App\Models\PayrollRunLine;
use App\Support\PayrollVarianceChecker;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PayrollRunLine
 */
class PayrollRunLineResource extends JsonResource
{
    // the review flags in the order the contract lists them; the first three come from the comparison, the rest from the stored warnings
    private const WARNING_FLAGS = ['deferred_deductions', 'missing_time_out', 'no_time_records', 'days_assumed', 'rate_starts_late'];

    public function __construct(PayrollRunLine $resource, protected readonly PayrollVarianceChecker $checker)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> the person of a line, from its frozen columns */
    public static function describeEmployee(PayrollRunLine $line): array
    {
        return [
            'id' => $line->employee_id,
            'employee_no' => $line->employee_no,
            'last_name' => $line->last_name,
            'first_name' => $line->first_name,
            'department' => $line->department_id === null ? null : ['id' => $line->department_id, 'name' => $line->department_name],
        ];
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee' => self::describeEmployee($this->resource),
            'pay_basis' => $this->pay_basis,
            ...$this->only(PayrollRunLine::MONEY_ATTRIBUTES),
            'previous_net_pay' => $this->checker->findPreviousNet($this->resource),
            'net_change_percent' => $this->checker->calculateChangePercent($this->resource),
            'flags' => $this->listFlags(),
            'blockers' => $this->blockers,
            'payment_method' => $this->payment_method,
            'is_paid' => $this->isPaid(),
            'paid_on' => $this->paid_on?->toDateString(),
        ];
    }

    /** @return list<string> */
    private function listFlags(): array
    {
        $warningFlags = array_values(array_intersect(self::WARNING_FLAGS, $this->warnings));

        return [...$this->checker->listFlags($this->resource), ...$warningFlags];
    }
}
