<?php

namespace App\Models;

use Database\Factories\EmployerProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The school's filing identity: one row, seeded by its migration, shown on every government report. */
class EmployerProfile extends Model
{
    /** @use HasFactory<EmployerProfileFactory> */
    use HasFactory;

    public const TRANSACTION_ATTEMPTS = 3;

    public const HEADER_FIELDS = [
        'registered_name', 'address', 'zip_code', 'tin', 'branch_code', 'rdo_code',
        'sss_employer_no', 'philhealth_pen', 'pagibig_employer_id', 'signatory_name', 'signatory_title',
    ];

    // the ZIP code stays optional
    public const REQUIRED_FIELDS = [
        'registered_name', 'address', 'tin', 'branch_code', 'rdo_code',
        'sss_employer_no', 'philhealth_pen', 'pagibig_employer_id', 'signatory_name', 'signatory_title',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = self::HEADER_FIELDS;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'updated_by' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // a new unsaved model when the row is missing, so a report still has an empty header
    public static function findCurrent(): self
    {
        return self::query()->orderBy('id')->first() ?? new self;
    }

    public function isComplete(): bool
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if ($this->getAttribute($field) === null) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function describeHeader(): array
    {
        return [...$this->only(self::HEADER_FIELDS), 'is_complete' => $this->isComplete()];
    }
}
