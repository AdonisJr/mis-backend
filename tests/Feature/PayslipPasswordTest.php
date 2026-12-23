<?php

namespace Tests\Feature;

use App\Jobs\SendPayslipEmail;
use App\Mail\PayslipMail;
use App\Models\PayrollPayslip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithPayslips;
use Tests\TestCase;

class PayslipPasswordTest extends TestCase
{
    use InteractsWithPayslips;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        Storage::fake(config('hr.disk'));
    }

    private function createGeneratedF1Payslip(): PayrollPayslip
    {
        $run = $this->createF1Run();
        $this->generatePayslips($run);

        return $run->payslips()->firstOrFail();
    }

    public function test_the_emailed_pdf_is_encrypted_while_the_stored_master_is_not(): void
    {
        Mail::fake();
        $payslip = $this->createGeneratedF1Payslip();

        $this->actAsHr()->postJson(sprintf(self::PAYSLIP_EMAILS_URL_FORMAT, $payslip->line->payroll_run_id), ['scope' => 'all'])->assertOk();

        Mail::assertSent(PayslipMail::class, fn (PayslipMail $mail) => str_starts_with($mail->pdfContents, '%PDF-') && str_contains($mail->pdfContents, '/Encrypt'));
        $this->assertStringNotContainsString('/Encrypt', Storage::disk(config('hr.disk'))->get($payslip->file_path));
    }

    public function test_the_password_is_the_employee_number_and_the_birth_month_and_day(): void
    {
        $payslip = $this->createGeneratedF1Payslip();

        $this->assertSame('EMP-01230704', $payslip->buildPassword());

        $payslip->line->employee->forceFill(['birth_date' => null])->save();
        $this->assertNull($payslip->refresh()->buildPassword());
    }

    public function test_c4_a_birth_date_removed_after_queuing_skips_the_send(): void
    {
        Mail::fake();
        $payslip = $this->createGeneratedF1Payslip();
        Queue::fake([SendPayslipEmail::class]);
        $this->actAsHr()->postJson(sprintf(self::PAYSLIP_EMAILS_URL_FORMAT, $payslip->line->payroll_run_id), ['scope' => 'all'])->assertOk();
        $payslip->line->employee->forceFill(['birth_date' => null])->save();

        (new SendPayslipEmail($payslip->id))->handle();

        $payslip->refresh();
        $this->assertSame(PayrollPayslip::DELIVERY_SKIPPED, $payslip->delivery_status);
        $this->assertSame(PayrollPayslip::SKIP_NO_BIRTH_DATE_MESSAGE, $payslip->delivery_reason);
        Mail::assertNothingSent();
    }
}
