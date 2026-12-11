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

];
