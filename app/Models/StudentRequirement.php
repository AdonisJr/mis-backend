<?php

namespace App\Models;

use Database\Factories\StudentRequirementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentRequirement extends Model
{
    /** @use HasFactory<StudentRequirementFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_WAIVED = 'waived';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_SUBMITTED, self::STATUS_WAIVED];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['date_submitted', 'remarks', 'is_original'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => self::STATUS_PENDING, 'is_original' => false];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = ['file_path'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'student_id' => 'integer',
            'requirement_type_id' => 'integer',
            'received_by_user_id' => 'integer',
            'date_submitted' => 'date',
            'is_original' => 'boolean',
            'file_size' => 'integer',
            'file_uploaded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<RequirementType, $this> */
    public function requirementType(): BelongsTo
    {
        return $this->belongsTo(RequirementType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    /** @return HasMany<StudentRequirementEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(StudentRequirementEvent::class)->orderByDesc('id');
    }
}
