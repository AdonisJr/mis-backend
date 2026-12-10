<?php

namespace Tests\Feature;

use App\Models\CashierCloseout;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithDashboard;
use Tests\Feature\Concerns\InteractsWithReports;
use Tests\TestCase;

class DashboardCollectionsTest extends TestCase
{
    use InteractsWithDashboard;
    use InteractsWithReports;
    use RefreshDatabase;

    private const TODAY = '2030-07-15';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssessmentFixtures();
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 10:00:00', self::MANILA));
    }

    /** @return array<string, array{string, int}> */
    public static function provideMonthEdges(): array
    {
        return [
            'first of the month' => ['2030-07-01', 1],
            'last of last month' => ['2030-06-30', 0],
        ];
    }

    /** @return array<string, mixed> */
    private function fetchCollections(?string $token = null): array
    {
        return $this->fetchDashboard($token ?? $this->adminToken, 'collections')->assertOk()->json('collections');
    }

    /**
     * @param  array<string, mixed>  $paymentFields
     */
    private function createPayment(string $amount, string $paymentDate, array $paymentFields = []): Payment
    {
        return Payment::factory()->create(['amount' => $amount, 'payment_date' => $paymentDate, ...$paymentFields]);
    }

    public function test_school_view_keys_and_today_totals(): void
    {
        $this->createPayment('1250.00', self::TODAY);
        $this->createPayment('300.50', self::TODAY);
        $this->createPayment('75.25', '2030-07-14');

        $collections = $this->fetchCollections();

        $this->assertSame(self::DASHBOARD_SCHOOL_COLLECTIONS_KEYS, array_keys($collections));
        $this->assertSame('school', $collections['scope']);
        $this->assertSame(self::TODAY, $collections['date']);
        $this->assertSame(['count' => 2, 'total' => '1550.50'], $collections['today']);
        $this->assertSame(['from' => '2030-07-01', 'count' => 3, 'total' => '1625.75'], $collections['month']);
    }

    #[DataProvider('provideMonthEdges')]
    public function test_month_window_edges(string $paymentDate, int $expectedCount): void
    {
        $this->createPayment('1250.00', $paymentDate);

        $this->assertSame($expectedCount, $this->fetchCollections()['month']['count']);
    }

    public function test_daily_series_covers_thirty_days(): void
    {
        $this->createPayment('300.50', '2030-06-16');
        $this->createPayment('75.25', '2030-06-15');

        $daily = $this->fetchCollections()['daily'];

        $this->assertCount(30, $daily);
        $this->assertSame('2030-06-16', $daily[0]['date']);
        $this->assertSame('2030-07-15', $daily[29]['date']);
        $this->assertSame(['date' => '2030-06-16', 'count' => 1, 'total' => '300.50'], $daily[0]);
        $this->assertSame(['date' => '2030-06-17', 'count' => 0, 'total' => '0.00'], $daily[1]);
        $this->assertSame(1, array_sum(array_column($daily, 'count')));
    }

    public function test_outstanding_ar_matches_the_ar_aging_total(): void
    {
        $this->seedBillingLedger();

        $agingTotal = $this->fetchReport('ar-aging', 'as_of='.self::TODAY)->assertOk()->json('ar_aging.tie_out.aging_total');

        $this->assertSame($agingTotal, $this->fetchCollections()['outstanding_ar']);
        $this->assertNotSame(self::ZERO, $agingTotal);
    }

    public function test_cashier_sees_only_own_today(): void
    {
        $cashier = $this->createCashier();
        $this->createPayment('75.25', self::TODAY, ['recorded_by' => $cashier->id]);
        $this->createPayment('1250.00', self::TODAY, ['recorded_by' => User::factory()->cashier()->create()->id]);

        $collections = $this->fetchCollections($this->createTokenFor($cashier));

        $this->assertSame(self::DASHBOARD_OWN_COLLECTIONS_KEYS, array_keys($collections));
        $this->assertSame('own', $collections['scope']);
        $this->assertSame(['count' => 1, 'total' => '75.25'], $collections['today']);
    }

    public function test_cashier_open_total_skips_closed_days(): void
    {
        $cashier = $this->createCashier();
        $this->createPayment('75.25', self::TODAY, ['recorded_by' => $cashier->id]);
        $this->createPayment('300.50', '2030-07-14', ['recorded_by' => $cashier->id]);
        $this->createPayment('1250.00', '2030-07-13', ['recorded_by' => $cashier->id]);
        $this->createPayment('999.00', '2030-07-14', ['recorded_by' => User::factory()->cashier()->create()->id]);
        CashierCloseout::factory()->create(['cashier_id' => $cashier->id, 'business_date' => '2030-07-14']);
        CashierCloseout::factory()->submitted()->create(['cashier_id' => $cashier->id, 'business_date' => '2030-07-13']);

        $this->assertSame('375.75', $this->fetchCollections($this->createTokenFor($cashier))['open_total']);
    }

    public function test_cashier_with_accountant_role_gets_school_view(): void
    {
        $this->createPayment('1250.00', self::TODAY);

        $collections = $this->fetchCollections($this->createDashboardRoleToken(Role::CASHIER, Role::ACCOUNTANT));

        $this->assertSame('school', $collections['scope']);
        $this->assertSame(1, $collections['today']['count']);
    }

    public function test_voided_payments_are_left_out(): void
    {
        $this->createPayment('1250.00', self::TODAY);
        Payment::factory()->voided()->create(['amount' => '300.50', 'payment_date' => self::TODAY]);

        $this->assertSame(['count' => 1, 'total' => '1250.00'], $this->fetchCollections()['today']);
    }

    public function test_no_payments_returns_zero_series(): void
    {
        $collections = $this->fetchCollections();

        $this->assertSame(['count' => 0, 'total' => '0.00'], $collections['today']);
        $this->assertSame(['from' => '2030-07-01', 'count' => 0, 'total' => '0.00'], $collections['month']);
        $this->assertCount(30, $collections['daily']);
        $this->assertSame(['0.00'], array_values(array_unique(array_column($collections['daily'], 'total'))));
    }
}
