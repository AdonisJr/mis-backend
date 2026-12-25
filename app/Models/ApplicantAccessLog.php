<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApplicantAccessLog extends Model
{
    public const ACTION_RESUME_DOWNLOAD = 'resume_download';

    public const ACTIONS = [self::ACTION_RESUME_DOWNLOAD];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['applicant_id', 'actor_user_id', 'action', 'ip_address'];
}
