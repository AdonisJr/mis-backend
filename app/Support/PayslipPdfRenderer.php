<?php

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Options;

/** Turns payslip pages into PDF bytes; only the emailed copy is encrypted. */
class PayslipPdfRenderer
{
    private const DEFAULT_FONT = 'DejaVu Sans';

    private const PAPER_SIZE = 'A4';

    private const PAPER_ORIENTATION = 'portrait';

    private const VIEW_NAME = 'payslips.payslip';

    private const OWNER_PASSWORD_BYTES = 16;

    // print only: the employee may print the payslip but not edit or copy it
    private const ALLOWED_ACTIONS = ['print'];

    /** @param list<array<string, mixed>> $payslipPages one page each */
    public function renderPayslips(array $payslipPages): string
    {
        $pdfRenderer = $this->makeDompdf($payslipPages);

        return $pdfRenderer->output();
    }

    /** @param array<string, mixed> $payslipData */
    public function renderProtected(array $payslipData, string $password): string
    {
        $pdfRenderer = $this->makeDompdf([$payslipData]);
        $pdfRenderer->getCanvas()->get_cpdf()->setEncryption($password, bin2hex(random_bytes(self::OWNER_PASSWORD_BYTES)), self::ALLOWED_ACTIONS);

        return $pdfRenderer->output();
    }

    /** @param list<array<string, mixed>> $payslipPages */
    private function makeDompdf(array $payslipPages): Dompdf
    {
        $options = new Options;
        $options->setDefaultFont(self::DEFAULT_FONT);
        $options->setIsRemoteEnabled(false);
        $pdfRenderer = new Dompdf($options);
        $pdfRenderer->loadHtml(view(self::VIEW_NAME, ['payslips' => $payslipPages])->render());
        $pdfRenderer->setPaper(self::PAPER_SIZE, self::PAPER_ORIENTATION);
        $pdfRenderer->render();

        return $pdfRenderer;
    }
}
