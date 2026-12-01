<?php

namespace App\Models;

use Database\Factories\AttendanceScanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceScan extends Model
{
    /** @use HasFactory<AttendanceScanFactory> */
    use HasFactory;

    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    public const DIRECTIONS = [self::DIRECTION_IN, self::DIRECTION_OUT];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'student_attendance_id',
        'student_id',
        'school_year_id',
        'date',
        'scanned_at',
        'direction',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'student_attendance_id' => 'integer',
            'student_id' => 'integer',
            'school_year_id' => 'integer',
            'date' => 'date',
            'scanned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<StudentAttendance, $this> */
    public function studentAttendance(): BelongsTo
    {
        return $this->belongsTo(StudentAttendance::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<SchoolYear, $this> */
    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    public function resolveOppositeDirection(): string
    {
        return $this->direction === self::DIRECTION_IN ? self::DIRECTION_OUT : self::DIRECTION_IN;
    }
}
