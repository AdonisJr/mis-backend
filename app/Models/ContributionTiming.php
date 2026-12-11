<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContributionTiming extends Model
{
    public const CONTRIBUTIONS = ['sss', 'philhealth', 'pagibig'];

    public const TIMING_FIRST = 'first';

    public const TIMING_SECOND = 'second';

    public const TIMING_SPLIT = 'split';

    public const TIMINGS = [self::TIMING_FIRST, self::TIMING_SECOND, self::TIMING_SPLIT];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'contribution',
        'timing',
    ];
}
