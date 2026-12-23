<?php

namespace App\Http\Controllers;

use App\Models\EmployeeAuditLog;
use App\Models\PayrollRun;
use App\Support\EmployeeAuditTrail;
use App\Support\PayrollBankFileBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PayrollBankFileController extends Controller
{
    private const CONTENT_TYPE = 'text/csv; charset=UTF-8';

    private const DISPOSITION_FORMAT = 'attachment; filename="%s"';

    private const AUDITED_FIELDS = ['bank_account_no'];

    // errors arrive as JSON, so the fe reads a Blob error as JSON
    public function downloadBankFile(Request $request, int $id): Response
    {
        $run = PayrollRun::findOrFail($id);
        $fileBuilder = new PayrollBankFileBuilder($run);
        $bankLines = $fileBuilder->listBankLines();
        $fileBuilder->assertExportable($bankLines);

        DB::transaction(function () use ($request, $bankLines) {
            foreach ($bankLines as $line) {
                (new EmployeeAuditTrail($request, $line->employee))->record(EmployeeAuditLog::ACTION_BANK_FILE_EXPORT, self::AUDITED_FIELDS);
            }
        }, PayrollRun::TRANSACTION_ATTEMPTS);

        return response($fileBuilder->buildCsv($bankLines), Response::HTTP_OK, [
            'Content-Type' => self::CONTENT_TYPE,
            'Content-Disposition' => sprintf(self::DISPOSITION_FORMAT, sprintf(PayrollBankFileBuilder::FILE_NAME_FORMAT, $run->run_number)),
        ]);
    }
}
