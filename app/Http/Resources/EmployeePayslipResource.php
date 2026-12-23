<?php

namespace App\Http\Resources;

use App\Models\PayrollPayslip;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payslip as the employee's own list shows it. Expects `line.run.payPeriod` to be loaded.
 *
 * @mixin PayrollPayslip
 */
class EmployeePayslipResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $run = $this->line->run;
        $period = $run->payPeriod;

        return [
            'id' => $this->id,
            'line_id' => $this->payroll_run_line_id,
            'payroll_run' => [
                'id' => $run->id,
                'run_number' => $run->run_number,
                'type' => $run->type,
                'status' => $run->status,
                'pay_date' => $run->pay_date->toDateString(),
                'pay_period' => $period === null ? null : ['start_date' => $period->start_date->toDateString(), 'end_date' => $period->end_date->toDateString()],
            ],
            'net_pay' => $this->line->net_pay,
            'is_generated' => $this->isGenerated(),
            'generated_at' => $this->generated_at,
            'file_name' => $this->file_name,
            'delivery_status' => $this->delivery_status,
            'sent_at' => $this->sent_at,
            'can_download' => $this->isGenerated(),
        ];
    }
}
