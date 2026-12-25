<?php

namespace Tests\Feature;

use App\Models\BenefitEnrollment;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitSeparationTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createFullFortnightEmployee();
    }

    private function separate(string $separationDate): void
    {
        $this->actAsHr()->putJson(self::HR_EMPLOYEES_URL.'/'.$this->employee->id.'/separate', ['separation_date' => $separationDate, 'separation_reason' => 'Resigned'])->assertOk();
    }

    private function createEnrollment(array $fields = []): BenefitEnrollment
    {
        return BenefitEnrollment::factory()->create(['employee_id' => $this->employee->id, ...$fields]);
    }

    /** @return array{string, string|null} */
    private function readState(BenefitEnrollment $enrollment): array
    {
        $enrollment->refresh();

        return [$enrollment->status, $enrollment->end_date?->toDateString()];
    }

    public function test_separation_ends_the_active_enrollment_and_audits_once(): void
    {
        $enrollment = $this->createEnrollment();

        $this->separate('2030-09-10');

        $this->assertSame(['ended', '2030-09-10'], $this->readState($enrollment));
        $endedRows = EmployeeAuditLog::all()->filter(fn (EmployeeAuditLog $row) => $row->changed_fields === BenefitEnrollment::ENDED_AUDIT_FIELDS);
        $this->assertCount(1, $endedRows);
    }

    public function test_an_enrollment_that_never_started_is_deleted(): void
    {
        $enrollment = $this->createEnrollment(['effective_date' => '2030-10-01']);

        $this->separate('2030-09-10');

        $this->assertNull($enrollment->fresh());
    }

    public function test_a_later_end_date_is_clipped_and_an_earlier_one_stays(): void
    {
        $later = BenefitEnrollment::factory()->ended('2030-12-31')->create(['employee_id' => $this->employee->id]);
        $earlier = BenefitEnrollment::factory()->ended('2030-08-31')->create(['employee_id' => $this->employee->id]);

        $this->separate('2030-09-10');

        $this->assertSame(['ended', '2030-09-10'], $this->readState($later));
        $this->assertSame(['ended', '2030-08-31'], $this->readState($earlier));
    }

    public function test_the_period_of_the_separation_date_still_charges_in_full(): void
    {
        $this->enrollWithDependents($this->employee, 2);

        $this->separate('2030-09-10');

        $line = $this->findLine($this->createComputedRun(), $this->employee);
        $this->assertSame(['780.00', '1170.00'], $line->items->where('source', 'benefit')->pluck('amount')->values()->all());
    }

    public function test_an_enrollment_charged_after_the_separation_date_ends_at_that_periods_end(): void
    {
        $enrollment = $this->createEnrollment();
        $this->createPostedRun();

        $this->separate('2030-09-10');

        $this->assertSame(['ended', '2030-09-15'], $this->readState($enrollment));
    }
}
