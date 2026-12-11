<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmploymentContract;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class EmploymentContractTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private const JSON_HEADERS = ['Accept' => 'application/json'];

    private string $hrToken;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeHrDisk();
        $this->hrToken = $this->createHrToken();
        $this->employee = Employee::factory()->create();
    }

    private function contractsUrl(): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$this->employee->id.'/contracts';
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createContract(array $overrides = []): TestResponse
    {
        return $this->withToken($this->hrToken)->post($this->contractsUrl(), [
            'contract_type' => 'contractual',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'rate_at_signing' => '18000.00',
            'file' => $this->makePdf('contract.pdf'),
            ...$overrides,
        ], self::JSON_HEADERS);
    }

    private function createExpiringContract(?string $endDate, ?Employee $employee = null): EmploymentContract
    {
        return EmploymentContract::factory()->create(['employee_id' => ($employee ?? $this->employee)->id, 'end_date' => $endDate]);
    }

    public function test_create_returns_201_with_the_exact_keys(): void
    {
        $position = Position::factory()->create();

        $createResponse = $this->createContract(['position_id' => $position->id, 'remarks' => 'Probation'])
            ->assertCreated()
            ->assertJsonPath('contract.employee.id', $this->employee->id)
            ->assertJsonPath('contract.position', ['id' => $position->id, 'title' => $position->title])
            ->assertJsonPath('contract.rate_at_signing', '18000.00')
            ->assertJsonPath('contract.end_date', '2026-12-31')
            ->assertJsonPath('contract.file_name', 'contract.pdf');

        $this->assertSame(self::CONTRACT_KEYS, array_keys($createResponse->json('contract')));
        $this->assertSame(['id', 'employee_no', 'first_name', 'last_name', 'employment_status'], array_keys($createResponse->json('contract.employee')));
        $this->assertStringNotContainsString('file_path', $createResponse->getContent());
        Storage::disk(config('hr.disk'))->assertExists(EmploymentContract::firstOrFail()->file_path);
        $this->createContract(['end_date' => null])->assertCreated()->assertJsonPath('contract.end_date', null);
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $invalidCases = [
            'end before start' => [['end_date' => '2025-12-31'], 'end_date'],
            'zero rate' => [['rate_at_signing' => '0'], 'rate_at_signing'],
            'missing rate' => [['rate_at_signing' => null], 'rate_at_signing'],
            'bad type' => [['contract_type' => 'seasonal'], 'contract_type'],
            'bad file' => [['file' => UploadedFile::fake()->create('virus.exe', 10, 'application/pdf')], 'file'],
            'missing file' => [['file' => null], 'file'],
            'inactive position' => [['position_id' => Position::factory()->inactive()->create()->id], 'position_id'],
        ];

        foreach ($invalidCases as [$overrides, $errorField]) {
            $this->createContract($overrides)->assertUnprocessable()->assertJsonValidationErrors($errorField);
        }

        $this->assertSame(0, EmploymentContract::count());
        $this->assertSame([], $this->findStoredFilePaths());
    }

    public function test_end_date_equal_to_start_date_is_accepted(): void
    {
        $this->createContract(['start_date' => '2026-03-01', 'end_date' => '2026-03-01'])->assertCreated();
    }

    public function test_list_returns_the_employees_contracts(): void
    {
        $olderContract = EmploymentContract::factory()->create(['employee_id' => $this->employee->id, 'start_date' => '2018-01-01']);
        $newerContract = EmploymentContract::factory()->create(['employee_id' => $this->employee->id, 'start_date' => '2019-01-01']);
        EmploymentContract::factory()->create();

        $this->withToken($this->hrToken)->getJson($this->contractsUrl())
            ->assertOk()
            ->assertJsonCount(2, 'contracts')
            ->assertJsonPath('contracts.0.id', $newerContract->id)
            ->assertJsonPath('contracts.1.id', $olderContract->id);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/contracts')->assertNotFound();
    }

    public function test_update_with_and_without_a_file(): void
    {
        $this->createContract()->assertCreated();
        $contract = EmploymentContract::firstOrFail();
        $oldPath = $contract->file_path;

        $this->withToken($this->hrToken)->post(self::CONTRACTS_URL.'/'.$contract->id, [
            'contract_type' => 'regular', 'start_date' => '2026-01-01', 'rate_at_signing' => '20000.00',
        ], self::JSON_HEADERS)->assertOk()->assertJsonPath('contract.contract_type', 'regular')->assertJsonPath('contract.end_date', null);
        $this->assertSame($oldPath, $contract->fresh()->file_path);

        $this->withToken($this->hrToken)->post(self::CONTRACTS_URL.'/'.$contract->id, [
            'contract_type' => 'regular', 'start_date' => '2026-01-01', 'rate_at_signing' => '20000.00', 'file' => $this->makePdf('renewal.pdf'),
        ], self::JSON_HEADERS)->assertOk()->assertJsonPath('contract.file_name', 'renewal.pdf');
        Storage::disk(config('hr.disk'))->assertMissing($oldPath);
        $this->assertCount(1, $this->findStoredFilePaths());
    }

    public function test_delete_removes_the_row_and_the_file(): void
    {
        $this->createContract()->assertCreated();
        $contract = EmploymentContract::firstOrFail();

        $this->withToken($this->hrToken)->deleteJson(self::CONTRACTS_URL.'/'.$contract->id)->assertNoContent();

        $this->assertModelMissing($contract);
        $this->assertSame([], $this->findStoredFilePaths());
    }

    public function test_download_streams_the_file_and_audits(): void
    {
        $this->createContract()->assertCreated();
        $contract = EmploymentContract::firstOrFail();

        $downloadResponse = $this->withToken($this->hrToken)->get(self::CONTRACTS_URL.'/'.$contract->id.'/file')->assertOk();

        $this->assertSame('inline; filename="contract.pdf"', $downloadResponse->headers->get('Content-Disposition'));
        $this->assertSame(['employment_contract:'.$contract->id], EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD)->firstOrFail()->changed_fields);
        $this->withToken($this->hrToken)->getJson(self::CONTRACTS_URL.'/'.self::MISSING_ID.'/file')->assertNotFound();
    }

    public function test_expiring_30_includes_both_edges_and_excludes_outside_rows(): void
    {
        $todayContract = $this->createExpiringContract(today()->toDateString());
        $edgeContract = $this->createExpiringContract(today()->addDays(30)->toDateString());
        $this->createExpiringContract(today()->addDays(31)->toDateString());
        $this->createExpiringContract(today()->subDay()->toDateString());
        $this->createExpiringContract(null);

        $listResponse = $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL)->assertOk()->assertJsonPath('meta.total', 2);

        $this->assertSame([$todayContract->id, $edgeContract->id], $listResponse->json('contracts.*.id'));
        $this->assertSame(self::CONTRACT_KEYS, array_keys($listResponse->json('contracts.0')));
        $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL.'?days=30')->assertJsonPath('meta.total', 2);
    }

    public function test_expiring_60_includes_the_sixtieth_day_only(): void
    {
        $this->createExpiringContract(today()->addDays(45)->toDateString());
        $this->createExpiringContract(today()->addDays(60)->toDateString());
        $this->createExpiringContract(today()->addDays(61)->toDateString());

        $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL)->assertJsonPath('meta.total', 0);
        $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL.'?days=60')->assertJsonPath('meta.total', 2);
    }

    public function test_expiring_excludes_separated_employees(): void
    {
        $this->createExpiringContract(today()->addDays(5)->toDateString(), Employee::factory()->separated()->create());
        $this->createExpiringContract(today()->addDays(5)->toDateString(), Employee::factory()->onLeave()->create());

        $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL)->assertJsonPath('meta.total', 1);
    }

    public function test_expiring_rejects_a_window_other_than_30_or_60(): void
    {
        foreach (['45', '0', 'abc'] as $invalidDays) {
            $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL.'?days='.$invalidDays)->assertUnprocessable()->assertJsonValidationErrors('days');
        }
    }

    public function test_missing_contract_answers_404(): void
    {
        $missingUrl = self::CONTRACTS_URL.'/'.self::MISSING_ID;

        $this->withToken($this->hrToken)->post($missingUrl, ['contract_type' => 'regular', 'start_date' => '2026-01-01', 'rate_at_signing' => '1.00'], self::JSON_HEADERS)->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson($missingUrl)->assertNotFound();
        $missingEmployeeUrl = self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/contracts';
        $this->withToken($this->hrToken)->post($missingEmployeeUrl, [], self::JSON_HEADERS)->assertUnprocessable();
        $this->withToken($this->hrToken)->post($missingEmployeeUrl, ['contract_type' => 'regular', 'start_date' => '2026-01-01', 'rate_at_signing' => '1.00', 'file' => $this->makePdf()], self::JSON_HEADERS)->assertNotFound();
    }
}
