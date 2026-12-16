<?php

namespace App\Console\Commands;

use App\Support\LeaveAccrualRunner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class AccrueLeaveCommand extends Command
{
    private const DATE_FORMAT = 'Y-m-d';

    private const BAD_DATE_MESSAGE = 'The date must be Y-m-d.';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leave:accrue {--date= : Run date (Y-m-d); today in Manila when omitted}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Credit the leave accruals that are due and expire carried leave days';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dateOption = $this->option('date');

        if ($dateOption !== null && Validator::make(['date' => $dateOption], ['date' => 'date_format:'.self::DATE_FORMAT])->fails()) {
            $this->error(self::BAD_DATE_MESSAGE);

            return self::FAILURE;
        }

        $runDate = $dateOption === null ? CarbonImmutable::today() : CarbonImmutable::createFromFormat('!'.self::DATE_FORMAT, $dateOption);
        $runCounts = (new LeaveAccrualRunner($runDate))->run();
        $this->info(sprintf('Accrued %d and expired %d leave entries.', $runCounts['accrued'], $runCounts['expired']));

        return self::SUCCESS;
    }
}
