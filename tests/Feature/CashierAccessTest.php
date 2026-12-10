<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\PaymentPlan;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithPayments;
use Tests\TestCase;

class CashierAccessTest extends TestCase
{
    use InteractsWithPayments;
    use RefreshDatabase;

    private const MIS_URL = '/api/mis';

    private Student $student;

    private Section $section;

    private Enrollment $enrollment;

    private PaymentPlan $paymentPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssessmentFixtures();
        $this->student = $this->createEnrolledStudent(GradeLevel::STAGE_JHS);
        $this->enrollment = Enrollment::firstOrFail();
        $this->section = Section::findOrFail($this->enrollment->section_id);
        $this->paymentPlan = $this->createCashPlan();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideRegistryRoutes(): array
    {
        return [
            'students list' => ['GET', '/students'],
            'students create' => ['POST', '/students'],
            'students update' => ['PUT', '/students/{student}'],
            'students delete' => ['DELETE', '/students/{student}'],
            'sections list' => ['GET', '/sections'],
            'sections rollover preview' => ['GET', '/sections/{section}/rollover-preview'],
            'sections rollover' => ['POST', '/sections/{section}/rollover'],
            'sections complete' => ['PUT', '/sections/{section}/complete'],
            'enrollments list' => ['GET', '/enrollments'],
            'enrollments enroll' => ['POST', '/enrollments'],
            'enrollments move' => ['PUT', '/enrollments/{enrollment}/move'],
            'enrollments drop' => ['PUT', '/enrollments/{enrollment}/drop'],
            'enrollments transfer' => ['PUT', '/enrollments/{enrollment}/transfer'],
            'enrollments complete' => ['PUT', '/enrollments/{enrollment}/complete'],
            'assessment candidates' => ['GET', '/assessments/candidates'],
            'assessment preview' => ['POST', '/assessments/preview'],
            'assessment create' => ['POST', '/assessments'],
            'assessment reassess' => ['POST', '/assessments/{enrollment}/reassess'],
            'payment plans list' => ['GET', '/payment-plans'],
            'payment plans show' => ['GET', '/payment-plans/{paymentPlan}'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideCashControlRoutes(): array
    {
        return [
            'closeouts list' => ['GET', '/cashier-closeouts'],
            'closeout show' => ['GET', '/cashier-closeouts/{id}'],
            'closeout verify' => ['PUT', '/cashier-closeouts/{id}/verify'],
            'closeout reopen' => ['PUT', '/cashier-closeouts/{id}/reopen'],
            'deposits list' => ['GET', '/bank-deposits'],
            'deposits undeposited' => ['GET', '/bank-deposits/undeposited'],
            'deposit show' => ['GET', '/bank-deposits/{id}'],
            'deposit create' => ['POST', '/bank-deposits'],
            'deposit void' => ['PUT', '/bank-deposits/{id}/void'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideGovernmentRoutes(): array
    {
        return [
            'programs' => ['GET', '/government-claims/programs'],
            'eligible students' => ['GET', '/government-claims/eligible-students'],
            'claims list' => ['GET', '/government-claims'],
            'claim show' => ['GET', '/government-claims/{id}'],
            'claim create' => ['POST', '/government-claims'],
            'claim lines update' => ['PUT', '/government-claims/{id}/lines'],
            'claim submit' => ['PUT', '/government-claims/{id}/submit'],
            'claim cancel' => ['PUT', '/government-claims/{id}/cancel'],
            'collection create' => ['POST', '/government-claims/{id}/collections'],
            'collection void' => ['PUT', '/government-collections/{id}/void'],
            'line disallow' => ['PUT', '/government-claim-lines/{id}/disallow'],
            'line undo disallowance' => ['PUT', '/government-claim-lines/{id}/undo-disallowance'],
            'report' => ['GET', '/reports/government-receivables'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideDisbursementRoutes(): array
    {
        return [
            'payees list' => ['GET', '/payees'],
            'payee show' => ['GET', '/payees/{id}'],
            'payee create' => ['POST', '/payees'],
            'payee update' => ['PUT', '/payees/{id}'],
            'payee deactivate' => ['PUT', '/payees/{id}/deactivate'],
            'payee reactivate' => ['PUT', '/payees/{id}/reactivate'],
            'payee delete' => ['DELETE', '/payees/{id}'],
            'vouchers list' => ['GET', '/disbursement-vouchers'],
            'voucher show' => ['GET', '/disbursement-vouchers/{id}'],
            'voucher create' => ['POST', '/disbursement-vouchers'],
            'voucher update' => ['PUT', '/disbursement-vouchers/{id}'],
            'voucher approve' => ['PUT', '/disbursement-vouchers/{id}/approve'],
            'voucher release' => ['PUT', '/disbursement-vouchers/{id}/release'],
            'voucher cancel' => ['PUT', '/disbursement-vouchers/{id}/cancel'],
            'voucher void' => ['PUT', '/disbursement-vouchers/{id}/void'],
            'check register' => ['GET', '/reports/check-register'],
        ];
    }

    #[DataProvider('provideDisbursementRoutes')]
    public function test_cashier_gets_403_on_disbursement_routes(string $method, string $uriPattern): void
    {
        $tables = ['payees', 'disbursement_vouchers', 'journal_entries'];
        $snapshot = array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), $tables);

        $this->sendAs($this->createCashierToken(), $method, self::MIS_URL.str_replace('{id}', '1', $uriPattern), ['reason' => 'x', 'void_reason' => 'x'])
            ->assertForbidden()
            ->assertExactJson(self::FORBIDDEN_BODY);

        $this->assertEquals($snapshot, array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), $tables));
    }

    #[DataProvider('provideGovernmentRoutes')]
    public function test_cashier_gets_403_on_government_routes(string $method, string $uriPattern): void
    {
        $tables = ['government_claims', 'government_collections', 'journal_entries'];
        $snapshot = array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), $tables);

        $this->sendAs($this->createCashierToken(), $method, self::MIS_URL.str_replace('{id}', '1', $uriPattern), ['reason' => 'x', 'void_reason' => 'x'])
            ->assertForbidden()
            ->assertExactJson(self::FORBIDDEN_BODY);

        $this->assertEquals($snapshot, array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), $tables));
    }

    #[DataProvider('provideCashControlRoutes')]
    public function test_cashier_gets_403_on_cash_control_routes(string $method, string $uriPattern): void
    {
        $snapshot = $this->snapshotCashControlTables();

        $this->sendAs($this->createCashierToken(), $method, self::MIS_URL.str_replace('{id}', '1', $uriPattern), ['reason' => 'x', 'void_reason' => 'x'])
            ->assertForbidden()
            ->assertExactJson(self::FORBIDDEN_BODY);

        $this->assertEquals($snapshot, $this->snapshotCashControlTables());
    }

    public function test_cashier_can_use_own_day_closeout_routes(): void
    {
        $cashierToken = $this->createCashierToken();
        $ownDayUrl = self::MIS_URL.'/cashier-closeouts';

        $this->sendAs($cashierToken, 'GET', $ownDayUrl.'/my-day')->assertOk();
        $this->sendAs($cashierToken, 'PUT', $ownDayUrl.'/my-day/counts', ['denominations' => ['bill_1000' => 1], 'counted_check_total' => '0.00'])->assertOk();
        $this->sendAs($cashierToken, 'PUT', $ownDayUrl.'/my-day/submit', ['remark' => 'Counted'])->assertOk();
        $this->sendAs($cashierToken, 'GET', $ownDayUrl.'/mine')->assertOk();
    }

    #[DataProvider('provideRegistryRoutes')]
    public function test_cashier_gets_403_on_registry_routes(string $method, string $uriPattern): void
    {
        $snapshot = $this->snapshotRegistryTables();

        $this->sendAs($this->createCashierToken(), $method, self::MIS_URL.$this->buildTargetUri($uriPattern), $this->buildRoutePayload())
            ->assertForbidden()
            ->assertExactJson(self::FORBIDDEN_BODY);

        $this->assertEquals($snapshot, $this->snapshotRegistryTables());
    }

    public function test_cashier_can_use_any_staff_routes(): void
    {
        $cashierToken = $this->createCashierToken();
        $baseUrl = self::MIS_URL;

        $this->sendAs($cashierToken, 'GET', $baseUrl.'/user')->assertOk()->assertJsonPath('user.roles', ['cashier']);
        $this->sendAs($cashierToken, 'GET', $baseUrl.'/school-years/get-active')->assertOk();
        $this->sendAs($cashierToken, 'GET', $baseUrl.'/terms/get-active')->assertOk();
        $this->sendAs($cashierToken, 'GET', $baseUrl.'/school-years')->assertOk();
        $this->sendAs($cashierToken, 'GET', $baseUrl.'/school-years/'.$this->schoolYear->id.'/terms')->assertOk();
        $this->sendAs($cashierToken, 'GET', $baseUrl.'/grade-levels')->assertOk();
        $this->sendAs($cashierToken, 'GET', $baseUrl.'/programs')->assertOk();
        $this->sendAs($cashierToken, 'POST', $baseUrl.'/logout')->assertNoContent();
    }

    private function buildTargetUri(string $uriPattern): string
    {
        return str_replace(
            ['{student}', '{section}', '{enrollment}', '{paymentPlan}'],
            [$this->student->id, $this->section->id, $this->enrollment->id, $this->paymentPlan->id],
            $uriPattern,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRoutePayload(): array
    {
        return [
            'student_id' => $this->student->id,
            'school_year_id' => $this->schoolYear->id,
            'payment_plan_id' => $this->paymentPlan->id,
        ];
    }

    /**
     * @return list<array<int, object>>
     */
    private function snapshotCashControlTables(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->all(),
            ['cashier_closeouts', 'bank_deposits', 'journal_entries'],
        );
    }

    /**
     * @return list<array<int, object>>
     */
    private function snapshotRegistryTables(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->all(),
            ['students', 'sections', 'enrollments', 'assessments', 'payment_plans'],
        );
    }
}
