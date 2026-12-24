<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\ApplicationStageEvent;
use App\Models\Interview;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class ApplicantPurgeTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private const RUN_DATE = '2091-01-01';

    private const CUTOFF_DATE_TIME = '2090-01-01 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeHrDisk();
    }

    private function createClosedApplicant(string $lastEventAt, string $stage = 'rejected'): Applicant
    {
        $application = Application::factory()->atStage($stage)->create();
        ApplicationStageEvent::factory()->on($lastEventAt)->create(['application_id' => $application->id, 'to_stage' => $stage, 'note' => 'Private note']);

        return $application->applicant;
    }

    private function runPurge(string $runDate = self::RUN_DATE): void
    {
        $this->artisan('recruitment:purge-applicants', ['--date' => $runDate])->assertExitCode(0);
    }

    public function test_an_applicant_whose_last_event_is_on_the_cutoff_date_is_purged_and_one_a_day_later_is_kept(): void
    {
        $onCutoff = $this->createClosedApplicant(self::CUTOFF_DATE_TIME);
        $dayAfter = $this->createClosedApplicant('2090-01-02 08:00:00', 'withdrawn');

        $this->artisan('recruitment:purge-applicants', ['--date' => self::RUN_DATE])->expectsOutput('Purged 1 applicants.')->assertExitCode(0);

        $this->assertNotNull($onCutoff->fresh()->purged_at);
        $this->assertNull($dayAfter->fresh()->purged_at);
        $this->assertNotNull($dayAfter->fresh()->last_name);
    }

    public function test_the_personal_fields_the_notes_and_the_file_are_cleared(): void
    {
        $applicantId = $this->uploadApplicantResume($this->createHrToken())->json('applicant.id');
        $application = Application::factory()->atStage('rejected')->create(['applicant_id' => $applicantId]);
        ApplicationStageEvent::factory()->on(self::CUTOFF_DATE_TIME)->create(['application_id' => $application->id, 'to_stage' => 'rejected', 'note' => 'Private note']);
        $interview = Interview::factory()->create(['application_id' => $application->id, 'notes' => 'Private notes', 'recommendation' => 'Do not hire']);
        $this->assertCount(1, $this->findStoredFilePaths());

        $this->runPurge();

        $applicant = Applicant::findOrFail($applicantId);
        foreach (Applicant::PERSONAL_FIELDS as $personalField) {
            $this->assertNull($applicant->{$personalField}, $personalField);
        }

        $this->assertSame('referral', $applicant->source);
        $this->assertNotNull($applicant->purged_at);
        $this->assertNull(ApplicationStageEvent::where('application_id', $application->id)->value('note'));
        $this->assertSame([null, null], [$interview->fresh()->notes, $interview->fresh()->recommendation]);
        $this->assertSame([], Storage::disk(config('hr.disk'))->allFiles());
    }

    public function test_the_application_and_event_rows_stay_so_the_counts_remain_queryable(): void
    {
        $applicant = $this->createClosedApplicant(self::CUTOFF_DATE_TIME);

        $this->runPurge();

        $this->assertSame(1, Application::where('applicant_id', $applicant->id)->where('stage', 'rejected')->count());
        $this->assertSame(1, ApplicationStageEvent::count());
        $this->assertSame(1, Applicant::count());
    }

    public function test_an_applicant_with_an_open_application_or_none_is_never_purged(): void
    {
        $mixedApplicant = $this->createClosedApplicant(self::CUTOFF_DATE_TIME);
        Application::factory()->atStage('interview')->create(['applicant_id' => $mixedApplicant->id]);
        $noApplications = Applicant::factory()->create();

        $this->runPurge();

        $this->assertNull($mixedApplicant->fresh()->purged_at);
        $this->assertNull($noApplications->fresh()->purged_at);
    }

    public function test_a_hired_applicant_is_kept(): void
    {
        $application = Application::factory()->atStage('hired')->create();
        ApplicationStageEvent::factory()->on(self::CUTOFF_DATE_TIME)->create(['application_id' => $application->id, 'to_stage' => 'hired']);

        $this->artisan('recruitment:purge-applicants', ['--date' => self::RUN_DATE])->expectsOutput('Purged 0 applicants.')->assertExitCode(0);

        $this->assertNull($application->applicant->fresh()->purged_at);
    }

    public function test_the_retention_months_come_from_the_config(): void
    {
        $applicant = $this->createClosedApplicant('2090-06-30 10:00:00');
        $this->runPurge();
        $this->assertNull($applicant->fresh()->purged_at);

        config(['hr.applicant_retention_months' => 6]);
        $this->runPurge();
        $this->assertNotNull($applicant->fresh()->purged_at);
    }

    public function test_a_second_run_purges_nothing_more(): void
    {
        $this->createClosedApplicant(self::CUTOFF_DATE_TIME);
        $this->runPurge();

        $this->artisan('recruitment:purge-applicants', ['--date' => self::RUN_DATE])->expectsOutput('Purged 0 applicants.')->assertExitCode(0);
    }

    public function test_a_bad_date_fails_with_exit_code_1(): void
    {
        $applicant = $this->createClosedApplicant(self::CUTOFF_DATE_TIME);

        $this->artisan('recruitment:purge-applicants', ['--date' => '2091-13-01'])->expectsOutput('The date must be Y-m-d.')->assertExitCode(1);

        $this->assertNull($applicant->fresh()->purged_at);
    }

    public function test_the_command_is_scheduled_daily_at_one(): void
    {
        $purgeEvents = collect(app(Schedule::class)->events())->filter(fn (Event $event) => str_contains($event->command, 'recruitment:purge-applicants'));

        $this->assertCount(1, $purgeEvents);
        $this->assertSame('0 1 * * *', $purgeEvents->first()->expression);
    }
}
