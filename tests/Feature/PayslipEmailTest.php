<?php

namespace Tests\Feature;

use App\Jobs\SendPayslipEmail;
use App\Mail\PayslipMail;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Feature\Concerns\InteractsWithPayslips;
use Tests\TestCase;

class PayslipEmailTest extends TestCase
{
    use InteractsWithPayslips;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        Storage::fake(config('hr.disk'));
    }

    private function sendEmails(PayrollRun $run, string $scope = 'all'): TestResponse
    {
        return $this->actAsHr()->postJson(sprintf(self::PAYSLIP_EMAILS_URL_FORMAT, $run->id), ['scope' => $scope]);
    }

    private function resend(PayrollPayslip $payslip): TestResponse
    {
        return $this->actAsHr()->postJson(sprintf(self::PAYSLIP_RESEND_URL_FORMAT, $payslip->id));
    }

    // the F1 run (EMP-0123) plus a second emailable employee, all generated
    private function createTwoPayslipRun(): PayrollRun
    {
        $run = $this->createF1Run();
        $this->createGeneratedPayslip($run);

        return $run;
    }

    public function test_scope_all_queues_every_eligible_payslip_with_one_audit_row_each(): void
    {
        Queue::fake();
        $run = $this->createTwoPayslipRun();

        $response = $this->sendEmails($run)->assertOk();

        $this->assertCount(2, $response->json('payslips'));
        $this->assertSame(self::PAYSLIP_ROW_KEYS, array_keys($response->json('payslips.0')));
        Queue::assertPushed(SendPayslipEmail::class, 2);
        $payslips = $run->payslips()->get();
        $this->assertSame([PayrollPayslip::DELIVERY_QUEUED], $payslips->pluck('delivery_status')->unique()->all());
        $this->assertSame([1], $payslips->pluck('attempt_count')->unique()->all());
        $auditRows = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_EMAIL)->get();
        $this->assertEqualsCanonicalizing(
            $payslips->map(fn (PayrollPayslip $payslip) => ['payroll_run_line:'.$payslip->payroll_run_line_id])->all(),
            $auditRows->pluck('changed_fields')->all(),
        );
    }

    public function test_the_job_sends_the_mail_marks_sent_and_includes_a_separated_employee(): void
    {
        Mail::fake();
        $run = $this->createF1Run();
        $this->createGeneratedPayslip($run, ['employment_status' => Employee::STATUS_SEPARATED, 'personal_email' => 'former@school.test']);

        $this->sendEmails($run)->assertOk();

        Mail::assertSent(PayslipMail::class, 2);
        Mail::assertSent(PayslipMail::class, fn (PayslipMail $mail) => $mail->hasTo(self::F1_EMAIL));
        Mail::assertSent(PayslipMail::class, fn (PayslipMail $mail) => $mail->hasTo('former@school.test'));
        $payslips = $run->payslips()->get();
        $this->assertSame([PayrollPayslip::DELIVERY_SENT], $payslips->pluck('delivery_status')->unique()->all());
        $this->assertNotContains(null, $payslips->pluck('sent_at')->all());
    }

    public function test_c5_a_line_without_any_address_is_skipped_and_a_login_email_is_the_fallback(): void
    {
        Mail::fake();
        Queue::fake([SendPayslipEmail::class]);
        $run = $this->createF1Run();
        $line = $run->lines()->firstOrFail();
        $line->employee->forceFill(['personal_email' => null])->save();
        $loginEmployee = $this->createGeneratedPayslip($run, ['personal_email' => null, 'user_id' => User::factory()->create(['email' => 'login@school.test'])->id]);

        $this->sendEmails($run)->assertOk();

        $skipped = $line->payslip()->firstOrFail();
        $this->assertSame(PayrollPayslip::DELIVERY_SKIPPED, $skipped->delivery_status);
        $this->assertSame(PayrollPayslip::SKIP_NO_EMAIL_MESSAGE, $skipped->delivery_reason);
        $this->assertSame(0, $skipped->attempt_count);
        $this->assertSame(1, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_EMAIL)->count());
        Queue::assertPushed(SendPayslipEmail::class, 1);

        (new SendPayslipEmail($loginEmployee->id))->handle();

        Mail::assertSent(PayslipMail::class, fn (PayslipMail $mail) => $mail->hasTo('login@school.test'));
    }

    public function test_c16_the_mail_has_no_amount_and_carries_the_named_attachment(): void
    {
        Mail::fake();
        $run = $this->createF1Run();
        $this->generatePayslips($run);

        $this->sendEmails($run)->assertOk();

        Mail::assertSent(PayslipMail::class, function (PayslipMail $mail) use ($run) {
            $subject = $mail->envelope()->subject;
            $body = $mail->render();

            $this->assertSame('Your payslip for '.$run->run_number.' (pay date 2091-02-13)', $subject);
            $this->assertStringNotContainsString('11542.50', $subject.$body);
            $this->assertStringNotContainsString('11,542.50', $subject.$body);

            return $mail->hasAttachedData($mail->pdfContents, 'payslip-'.$run->run_number.'-EMP-0123.pdf', ['mime' => 'application/pdf']);
        });
    }

    public function test_c3_a_transport_failure_marks_failed_without_the_address_and_a_resend_queues_again(): void
    {
        Log::spy();
        $run = $this->createF1Run();
        $this->generatePayslips($run);
        $payslip = $run->payslips()->firstOrFail();
        Mail::shouldReceive('to')->andThrow(new TransportException('smtp down'));

        $this->sendEmails($run)->assertOk();

        $payslip->refresh();
        $this->assertSame(PayrollPayslip::DELIVERY_FAILED, $payslip->delivery_status);
        $this->assertSame(PayrollPayslip::SEND_FAILED_MESSAGE, $payslip->delivery_reason);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Payslip email failed'
            && $context === ['payslip_id' => $payslip->id, 'exception' => TransportException::class]
            && ! str_contains(json_encode($context), self::F1_EMAIL));

        Queue::fake([SendPayslipEmail::class]);
        $this->resend($payslip)->assertOk()->assertJsonPath('payslip.delivery_status', PayrollPayslip::DELIVERY_QUEUED);

        $this->assertSame(2, $payslip->refresh()->attempt_count);
        Queue::assertPushed(SendPayslipEmail::class, 1);
    }

    public function test_scope_failed_leaves_a_not_sent_payslip_untouched(): void
    {
        Queue::fake();
        $run = $this->createTwoPayslipRun();
        [$failedPayslip, $notSentPayslip] = $run->payslips()->orderBy('id')->get()->all();
        $failedPayslip->forceFill(['delivery_status' => PayrollPayslip::DELIVERY_FAILED])->save();

        $this->sendEmails($run, 'failed')->assertOk();

        Queue::assertPushed(SendPayslipEmail::class, 1);
        $this->assertSame(PayrollPayslip::DELIVERY_QUEUED, $failedPayslip->refresh()->delivery_status);
        $this->assertSame(PayrollPayslip::DELIVERY_NOT_SENT, $notSentPayslip->refresh()->delivery_status);
    }

    public function test_a_skipped_payslip_is_sent_by_a_resend_once_an_address_exists_and_an_ungenerated_one_is_refused(): void
    {
        Mail::fake();
        $run = $this->createF1Run();
        $this->generatePayslips($run);
        $payslip = $run->payslips()->firstOrFail();
        $payslip->forceFill(['delivery_status' => PayrollPayslip::DELIVERY_SKIPPED, 'delivery_reason' => PayrollPayslip::SKIP_NO_EMAIL_MESSAGE])->save();

        $this->resend($payslip)->assertOk()->assertJsonPath('payslip.delivery_status', PayrollPayslip::DELIVERY_SENT);

        Mail::assertSent(PayslipMail::class, 1);
        $ungenerated = PayrollPayslip::factory()->create(['payroll_run_line_id' => $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => 'EMP-0777', 'last_name' => 'Zed']))->id]);
        $this->resend($ungenerated)->assertUnprocessable()->assertJsonValidationErrors(['payslip']);
    }

    public function test_c2_a_resend_while_queued_is_refused_without_a_push_or_an_audit_row(): void
    {
        Queue::fake();
        $run = $this->createF1Run();
        $this->generatePayslips($run);
        $payslip = $run->payslips()->firstOrFail();
        $payslip->forceFill(['delivery_status' => PayrollPayslip::DELIVERY_QUEUED])->save();

        $this->resend($payslip)->assertUnprocessable()->assertJsonValidationErrors(['delivery_status']);

        Queue::assertNothingPushed();
        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_EMAIL)->count());
    }

    public function test_c1_a_second_submit_is_refused_and_the_jobs_are_pushed_once(): void
    {
        Queue::fake();
        $run = $this->createTwoPayslipRun();

        $this->sendEmails($run)->assertOk();
        $this->sendEmails($run)->assertUnprocessable()->assertJsonValidationErrors(['run']);

        Queue::assertPushed(SendPayslipEmail::class, 2);
        $this->assertSame([1], $run->payslips()->pluck('attempt_count')->unique()->all());
    }

    public function test_c12_an_unposted_run_and_a_bad_scope_are_refused(): void
    {
        Queue::fake();

        foreach (['approved', 'computed'] as $runState) {
            $run = $this->createPayslipRun($runState);
            $this->sendEmails($run)->assertUnprocessable()->assertJsonValidationErrors(['status']);
        }

        $postedRun = $this->createF1Run();
        $url = sprintf(self::PAYSLIP_EMAILS_URL_FORMAT, $postedRun->id);

        foreach ([[], ['scope' => 'bogus']] as $body) {
            $this->actAsHr()->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors(['scope']);
        }

        Queue::assertNothingPushed();
    }
}
