<?php

namespace App\Http\Resources;

use App\Models\PayrollRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin array{columns: list<array<string, string>>, rows: list<array<string, mixed>>, department_totals: list<array<string, mixed>>, totals: array<string, mixed>}
 */
class PayrollRegisterResource extends JsonResource
{
    public function __construct(array $register, private readonly PayrollRun $run)
    {
        parent::__construct($register);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'payroll_run' => new PayrollRunResource($this->run),
            'columns' => $this->resource['columns'],
            'rows' => array_map(fn (array $row) => [...$row, 'employee' => PayrollRunLineResource::describeEmployee($row['employee'])], $this->resource['rows']),
            'department_totals' => $this->resource['department_totals'],
            'totals' => $this->resource['totals'],
        ];
    }
}
