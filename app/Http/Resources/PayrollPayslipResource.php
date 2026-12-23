<?php

namespace App\Http\Resources;

use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One payroll line with the state of its payslip, which may not exist yet. Expects `payslip` to be loaded.
 *
 * @mixin PayrollRunLine
 */
class PayrollPayslipResource extends JsonResource
{
    public function __construct(PayrollRunLine $resource, private readonly PayrollRun $run)
    {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payslip = $this->payslip;
        $isGenerated = $payslip?->isGenerated() ?? false;
        $isQueued = $payslip?->isQueued() ?? false;

        return [
            'line_id' => $this->id,
            'payslip_id' => $payslip?->id,
            'employee' => PayrollRunLineResource::describeEmployee($this->resource),
            'net_pay' => $this->net_pay,
            'is_generated' => $isGenerated,
            'generated_at' => $payslip?->generated_at,
            'file_name' => $payslip?->file_name,
            'generation_error' => $payslip?->generation_error,
            'delivery_status' => $payslip?->delivery_status ?? PayrollPayslip::DELIVERY_NOT_SENT,
            'delivery_reason' => $payslip?->delivery_reason,
            'queued_at' => $payslip?->queued_at,
            'sent_at' => $payslip?->sent_at,
            'attempt_count' => $payslip?->attempt_count ?? 0,
            'can_download' => $isGenerated,
            'can_resend' => in_array($this->run->status, PayrollRun::POSTED_STATUSES, true) && $isGenerated && ! $isQueued,
        ];
    }
}
