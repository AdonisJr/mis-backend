<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeAuditLog extends Model
{
    public const ACTION_VIEW_SENSITIVE = 'view_sensitive';

    public const ACTION_REVEAL = 'reveal';

    public const ACTION_CREATE = 'create';

    public const ACTION_UPDATE = 'update';

    public const ACTION_RATE_CHANGE = 'rate_change';

    public const ACTION_DOCUMENT_DOWNLOAD = 'document_download';

    public const ACTION_PAYROLL_VIEW = 'payroll_view';

    public const ACTION_BANK_FILE_EXPORT = 'bank_file_export';

    public const ACTION_PAYSLIP_DOWNLOAD = 'payslip_download';

    public const ACTION_PAYSLIP_EMAIL = 'payslip_email';

    public const ACTION_GOVERNMENT_REPORT = 'government_report';

    public const ACTION_CHANGE_REQUEST_FILED = 'change_request_filed';

    public const ACTION_CHANGE_REQUEST_APPROVED = 'change_request_approved';

    public const ACTION_CHANGE_REQUEST_REJECTED = 'change_request_rejected';

    public const ACTION_CHANGE_REQUEST_CANCELLED = 'change_request_cancelled';

    public const ACTIONS = [
        self::ACTION_VIEW_SENSITIVE,
        self::ACTION_REVEAL,
        self::ACTION_CREATE,
        self::ACTION_UPDATE,
        self::ACTION_RATE_CHANGE,
        self::ACTION_DOCUMENT_DOWNLOAD,
        self::ACTION_PAYROLL_VIEW,
        self::ACTION_BANK_FILE_EXPORT,
        self::ACTION_PAYSLIP_DOWNLOAD,
        self::ACTION_PAYSLIP_EMAIL,
        self::ACTION_GOVERNMENT_REPORT,
        self::ACTION_CHANGE_REQUEST_FILED,
        self::ACTION_CHANGE_REQUEST_APPROVED,
        self::ACTION_CHANGE_REQUEST_REJECTED,
        self::ACTION_CHANGE_REQUEST_CANCELLED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['employee_id', 'actor_user_id', 'action', 'changed_fields', 'ip_address'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
