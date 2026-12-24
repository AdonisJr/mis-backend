<?php

return [

    /*
    |--------------------------------------------------------------------------
    | HR File Disk
    |--------------------------------------------------------------------------
    |
    | Employee documents and contracts are stored on this filesystem disk.
    | Use "local" in development and the "s3" disk (DigitalOcean Spaces) in
    | production.
    |
    */

    'disk' => env('HR_DISK', 'local'),

    'directory' => 'hr',

    /*
    |--------------------------------------------------------------------------
    | Applicant Retention
    |--------------------------------------------------------------------------
    |
    | Rejected and withdrawn applicants are anonymized this many months after
    | their last stage change.
    |
    */

    'applicant_retention_months' => (int) env('HR_APPLICANT_RETENTION_MONTHS', 12),

];
