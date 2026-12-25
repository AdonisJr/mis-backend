<?php

namespace App\Support;

use App\Models\Applicant;
use App\Models\ApplicationStageEvent;
use App\Models\Employee;
use App\Models\Interview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Anonymizes rejected and withdrawn applicants in place once the retention period has passed. */
class ApplicantRetentionPurger
{
    public function __construct(private readonly CarbonImmutable $runDate) {}

    public function purge(): int
    {
        $purgedCount = 0;

        foreach (Applicant::purgeableBy($this->buildCutoffDate())->orderBy('id')->pluck('id') as $applicantId) {
            $purgedCount += $this->purgeApplicant($applicantId) ? 1 : 0;
        }

        return $purgedCount;
    }

    private function buildCutoffDate(): CarbonImmutable
    {
        return $this->runDate->subMonthsNoOverflow((int) config('hr.applicant_retention_months'));
    }

    // re-checked under the lock, because an application can change between the id list and this row
    private function purgeApplicant(int $applicantId): bool
    {
        $stalePath = null;
        $purgedApplicant = DB::transaction(function () use ($applicantId, &$stalePath) {
            $applicant = Applicant::purgeableBy($this->buildCutoffDate())->whereKey($applicantId)->lockForUpdate()->first();

            if ($applicant === null) {
                return null;
            }

            $this->clearNotes($applicant);
            $stalePath = $applicant->anonymize();

            return $applicant;
        }, Employee::TRANSACTION_ATTEMPTS);

        if ($purgedApplicant === null) {
            return false;
        }

        // the file goes only after the commit, so a failed purge never loses it
        (new HrFileStore($purgedApplicant))->deleteFile($stalePath);

        return true;
    }

    private function clearNotes(Applicant $applicant): void
    {
        $applicationIds = $applicant->applications()->pluck('id');

        ApplicationStageEvent::whereIn('application_id', $applicationIds)->update(['note' => null]);
        Interview::whereIn('application_id', $applicationIds)->update(['notes' => null, 'recommendation' => null]);
    }
}
