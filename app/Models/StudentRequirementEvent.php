<?php

namespace App\Models;

use Database\Factories\StudentRequirementEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentRequirementEvent extends Model
{
    /** @use HasFactory<StudentRequirementEventFactory> */
    use HasFactory;

    public const FIELD_DATE_SUBMITTED = 'date_submitted';

    public const FIELD_REMARKS = 'remarks';

    public const FIELD_IS_ORIGINAL = 'is_original';

    public const FIELD_FILE = 'file';

    public const FIELDS = [self::FIELD_DATE_SUBMITTED, self::FIELD_REMARKS, self::FIELD_IS_ORIGINAL, self::FIELD_FILE];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['old_status', 'new_status', 'changed_fields'];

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

    /** @return BelongsTo<StudentRequirement, $this> */
    public function studentRequirement(): BelongsTo
    {
        return $this->belongsTo(StudentRequirement::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
