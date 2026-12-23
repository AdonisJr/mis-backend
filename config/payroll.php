<?php

return [
    // printed on every payslip; falls back to the app name
    'school_name' => env('PAYROLL_SCHOOL_NAME') ?: env('APP_NAME', 'Laravel'),

    // working days per year used to turn a monthly rate into a daily one (MIS-54 D7)
    'factor' => (int) env('PAYROLL_FACTOR', 261),

    'hours_per_day' => 8,

    // a net pay that moves more than this percent from the employee's last run of the same cut-off is flagged
    'net_change_percent' => 20,

    // percent of the hourly rate paid per minute class: `regular` for the first 8 hours, `overtime` beyond
    'premium_percents' => [
        'ordinary' => ['regular' => 125, 'overtime' => 125],
        'rest_day' => ['regular' => 130, 'overtime' => 169],
        'special' => ['regular' => 130, 'overtime' => 169],
        'special_rest_day' => ['regular' => 150, 'overtime' => 195],
        'regular_holiday' => ['regular' => 200, 'overtime' => 260],
        'regular_holiday_rest_day' => ['regular' => 260, 'overtime' => 338],
    ],
];
