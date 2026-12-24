<?php

namespace App\Models;

use Database\Factories\PayrollPayslipFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollPayslip extends Model
{
    /** @use HasFactory<PayrollPayslipFactory> */
    use HasFactory;

    public const DELIVERY_NOT_SENT = 'not_sent';

    public const DELIVERY_QUEUED = 'queued';

    public const DELIVERY_SENT = 'sent';

    public const DELIVERY_FAILED = 'failed';

    public const DELIVERY_SKIPPED = 'skipped';

    public const DELIVERY_STATUSES = [self::DELIVERY_NOT_SENT, self::DELIVERY_QUEUED, self::DELIVERY_SENT, self::DELIVERY_FAILED, self::DELIVERY_SKIPPED];

    public const EMAIL_SCOPE_ALL = 'all';

    public const EMAIL_SCOPE_FAILED = 'failed';

    public const EMAIL_SCOPES = [self::EMAIL_SCOPE_ALL, self::EMAIL_SCOPE_FAILED];

    public const STATUSES_BY_EMAIL_SCOPE = [
        self::EMAIL_SCOPE_ALL => [self::DELIVERY_NOT_SENT, self::DELIVERY_FAILED],
        self::EMAIL_SCOPE_FAILED => [self::DELIVERY_FAILED],
    ];

    public const FILE_MIME = 'application/pdf';

    public const FILE_NAME_FORMAT = 'payslip-%s-%s.pdf';

    public const BATCH_FILE_NAME_FORMAT = 'payslips-%s.pdf';

    // hr directory, run id, line id
    public const FILE_PATH_FORMAT = '%s/payslips/%d/%d.pdf';

    public const TRANSACTION_ATTEMPTS = 3;

    public const GENERATION_FAILED_MESSAGE = 'The payslip could not be built. Generate the missing payslips again.';

    public const SKIP_NO_EMAIL_MESSAGE = 'No email address on the employee record or the linked login.';

    public const SKIP_NO_BIRTH_DATE_MESSAGE = 'No birth date on the employee record, so the PDF password cannot be set.';

    public const SEND_FAILED_MESSAGE = 'The mailer did not accept the message. Try resending.';

    public const NOT_LOCKED_MESSAGE = 'Payslips exist only for an approved, posted or paid payroll run.';

    public const ALL_GENERATED_MESSAGE = 'Every payslip of this payroll run is already generated.';

    public const NONE_GENERATED_MESSAGE = 'No payslip of this payroll run is generated yet.';

    public const NOT_POSTED_MESSAGE = 'Payslips can be emailed only for a posted or paid payroll run.';

    public const NONE_TO_EMAIL_MESSAGE = 'No payslip is ready to email.';

    public const NOT_GENERATED_MESSAGE = 'This payslip is not generated yet.';

    public const ALREADY_QUEUED_MESSAGE = 'This payslip email is already queued.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['payroll_run_line_id', 'snapshot'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'delivery_status' => self::DELIVERY_NOT_SENT,
        'attempt_count' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'generated_at' => 'datetime',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'file_size' => 'integer',
            'attempt_count' => 'integer',
        ];
    }

    /** @return BelongsTo<PayrollRunLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollRunLine::class, 'payroll_run_line_id');
    }

    // HrFileStore::buildDownloadResponse reads file_mime off every file record
    /** @return Attribute<string, never> */
    protected function fileMime(): Attribute
    {
        return Attribute::get(fn () => self::FILE_MIME);
    }

    public function isGenerated(): bool
    {
        return $this->generated_at !== null;
    }

    public function isQueued(): bool
    {
        return $this->delivery_status === self::DELIVERY_QUEUED;
    }

    // the employee number followed by the birth month and day; null while the employee has no birth date
    public function buildPassword(): ?string
    {
        $birthMonthDay = $this->line->employee->formatBirthMonthDay();

        return $birthMonthDay === null ? null : $this->line->employee_no.$birthMonthDay;
    }

    public function buildFileName(): string
    {
        return sprintf(self::FILE_NAME_FORMAT, $this->line->run->run_number, $this->line->employee_no);
    }

    /** @return Collection<int, PayrollPayslip> newest run first */
    public static function listForEmployee(Employee $employee): Collection
    {
        return self::queryForEmployee($employee)->get();
    }

    /** @return Collection<int, PayrollPayslip> newest pay date first, posted or paid runs only */
    public static function listPostedForEmployee(Employee $employee): Collection
    {
        return self::queryForEmployee($employee)->whereIn('payroll_runs.status', PayrollRun::POSTED_STATUSES)->get();
    }

    /** @return Builder<PayrollPayslip> */
    private static function queryForEmployee(Employee $employee): Builder
    {
        return self::query()
            ->select('payroll_payslips.*')
            ->join('payroll_run_lines', 'payroll_run_lines.id', '=', 'payroll_payslips.payroll_run_line_id')
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_run_lines.payroll_run_id')
            ->where('payroll_run_lines.employee_id', $employee->id)
            ->orderByDesc('payroll_runs.pay_date')
            ->orderByDesc('payroll_runs.id')
            ->with('line.run.payPeriod');
    }
}
