<?php

namespace App\Console\Commands;

use App\Support\ApplicantRetentionPurger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class PurgeApplicantsCommand extends Command
{
    private const DATE_FORMAT = 'Y-m-d';

    private const BAD_DATE_MESSAGE = 'The date must be Y-m-d.';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'recruitment:purge-applicants {--date= : Run date (Y-m-d); today in Manila when omitted}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Anonymize rejected and withdrawn applicants after the retention period';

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
        $this->info(sprintf('Purged %d applicants.', (new ApplicantRetentionPurger($runDate))->purge()));

        return self::SUCCESS;
    }
}
