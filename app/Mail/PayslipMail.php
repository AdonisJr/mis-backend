<?php

namespace App\Mail;

use App\Models\PayrollPayslip;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent from SendPayslipEmail, which is the queued unit, so the Mailable itself is not queued. */
class PayslipMail extends Mailable
{
    private const SUBJECT_FORMAT = 'Your payslip for %s (pay date %s)';

    private const VIEW_NAME = 'mail.payslip';

    public function __construct(public readonly PayrollPayslip $payslip, public readonly string $pdfContents) {}

    public function envelope(): Envelope
    {
        $run = $this->payslip->line->run;

        return new Envelope(subject: sprintf(self::SUBJECT_FORMAT, $run->run_number, $run->pay_date->toDateString()));
    }

    public function content(): Content
    {
        return new Content(
            view: self::VIEW_NAME,
            with: ['firstName' => $this->payslip->line->first_name, 'runNumber' => $this->payslip->line->run->run_number],
        );
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdfContents, $this->payslip->buildFileName())->withMime(PayrollPayslip::FILE_MIME)];
    }
}
