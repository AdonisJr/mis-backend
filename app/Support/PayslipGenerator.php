<?php

namespace App\Support;

use App\Models\PayrollPayslip;
use App\Models\PayrollRunLine;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Renders and stores the unprotected master of one line; the snapshot is taken once and reused by every later render. */
class PayslipGenerator
{
    public function __construct(private readonly PayrollRunLine $line) {}

    public function generate(): PayrollPayslip
    {
        if ($this->line->payslip?->isGenerated()) {
            return $this->line->payslip;
        }

        $payslip = $this->prepareRow();
        $payslip->setRelation('line', $this->line);
        $fileBytes = (new PayslipPdfRenderer)->renderPayslips([(new PayslipDataBuilder($payslip))->build()]);
        $filePath = sprintf(PayrollPayslip::FILE_PATH_FORMAT, config('hr.directory'), $this->line->payroll_run_id, $this->line->id);

        if (Storage::disk(config('hr.disk'))->put($filePath, $fileBytes) === false) {
            throw new RuntimeException(HrFileStore::FILE_SAVE_FAILED_MESSAGE);
        }

        $payslip->forceFill([
            'file_path' => $filePath,
            'file_name' => $payslip->buildFileName(),
            'file_size' => strlen($fileBytes),
            'generated_at' => now(),
            'generation_error' => null,
        ])->save();

        return $this->line->setRelation('payslip', $payslip)->payslip;
    }

    // a row left by an earlier failed attempt keeps its place; only a missing snapshot is filled in
    private function prepareRow(): PayrollPayslip
    {
        $payslip = $this->line->payslip;

        if ($payslip === null) {
            return PayrollPayslip::create(['payroll_run_line_id' => $this->line->id, 'snapshot' => (new PayslipSnapshotBuilder($this->line))->build()]);
        }

        if ($payslip->snapshot === null) {
            $payslip->snapshot = (new PayslipSnapshotBuilder($this->line))->build();
            $payslip->save();
        }

        return $payslip;
    }
}
