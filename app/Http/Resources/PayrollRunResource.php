<?php

namespace App\Http\Resources;

use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Expects loadHeader() to have run, so a list needs no query per row.
 *
 * @mixin PayrollRun
 */
class PayrollRunResource extends JsonResource
{
    /** @return array{id: int, name: string}|null */
    public static function describePerson(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->name];
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isPreparer = $this->isPreparedBy($user);
        $isEditable = $this->isEditable();
        $blockedCount = (int) $this->getAttribute(PayrollRun::BLOCKED_COUNT_ATTRIBUTE);
        $canApprove = $this->isComputed() && $this->employee_count > 0 && $blockedCount === 0 && $user->hasAnyRole(Role::PAYROLL_APPROVER_ROLES) && ! $isPreparer;

        return [
            'id' => $this->id,
            'run_number' => $this->run_number,
            'type' => $this->type,
            'purpose' => $this->purpose,
            'thirteenth_month_percent' => $this->thirteenth_month_percent,
            'status' => $this->status,
            'pay_period' => $this->describePeriod(),
            'pay_date' => $this->pay_date->toDateString(),
            'as_of' => $this->findAsOf()?->toDateString(),
            'totals' => ['employee_count' => $this->employee_count, ...$this->only(PayrollRun::TOTAL_ATTRIBUTES)],
            'blocked_line_count' => $blockedCount,
            'prepared_by' => self::describePerson($this->preparer),
            'computed_by' => self::describePerson($this->computer),
            'computed_at' => $this->computed_at,
            'approved_by' => self::describePerson($this->approver),
            'approved_at' => $this->approved_at,
            'cancelled_by' => self::describePerson($this->canceller),
            'cancelled_at' => $this->cancelled_at,
            'cancel_reason' => $this->cancel_reason,
            'posted_at' => $this->posted_at,
            'paid_at' => $this->paid_at,
            'journal_entry_id' => $this->journal_entry_id,
            'is_preparer' => $isPreparer,
            'can_recompute' => $isEditable,
            'can_edit' => $isEditable,
            'can_approve' => $canApprove,
            'can_cancel' => $isEditable,
            'can_record_payment' => $this->isPosted() && $this->pay_date->lte(today()),
            'can_download_bank_file' => in_array($this->status, PayrollRun::POSTED_STATUSES, true) && (int) $this->getAttribute(PayrollRun::BANK_LINE_COUNT_ATTRIBUTE) > 0,
            'generated_payslip_count' => $this->countGeneratedPayslips(),
            'can_generate_payslips' => $this->canGeneratePayslips(),
            'can_download_payslips' => $this->hasPayslipFiles(),
            'can_email_payslips' => $this->canEmailPayslips(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /** @return array<string, mixed>|null */
    private function describePeriod(): ?array
    {
        $period = $this->payPeriod;

        if ($period === null) {
            return null;
        }

        return [
            ...PayPeriodResource::summarise($period),
            'cutoff_index' => $period->cutoff_index,
            'pay_schedule_name' => $period->paySchedule->name,
            'pay_frequency' => $period->paySchedule->frequency,
        ];
    }
}
