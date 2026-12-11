<?php

namespace App\Models;

use Database\Factories\HolidayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    /** @use HasFactory<HolidayFactory> */
    use HasFactory;

    public const TYPE_REGULAR = 'regular';

    public const TYPE_SPECIAL_NON_WORKING = 'special_non_working';

    public const TYPE_SPECIAL_WORKING = 'special_working';

    public const TYPE_SCHOOL_DECLARED_NO_CLASS = 'school_declared_no_class';

    public const TYPES = [self::TYPE_REGULAR, self::TYPE_SPECIAL_NON_WORKING, self::TYPE_SPECIAL_WORKING, self::TYPE_SCHOOL_DECLARED_NO_CLASS];

    public const PAY_HOLIDAY_TYPES = [self::TYPE_REGULAR, self::TYPE_SPECIAL_NON_WORKING];

    public const TRANSACTION_ATTEMPTS = 3;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['date', 'name', 'type'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
        ];
    }

    public function isPayHoliday(): bool
    {
        return in_array($this->type, self::PAY_HOLIDAY_TYPES, true);
    }
}
