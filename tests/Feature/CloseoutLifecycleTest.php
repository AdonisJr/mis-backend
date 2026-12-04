<?php

namespace Tests\Feature;

use App\Http\Controllers\CashierCloseoutController;
use App\Models\CashierCloseout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithCloseouts;
use Tests\TestCase;

class CloseoutLifecycleTest extends TestCase
{
    use InteractsWithCloseouts;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $assessment;

    private string $cashierToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssessmentFixtures();
        $this->assessment = $this->assessForPayments(self::TUITION_AMOUNT, ['2030-08-15', '2030-09-15']);
        $this->cashierToken = $this->createCashierToken();
        $this->freezeBusinessDay();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function provideBadCounts(): array
    {
        return [
            'unknown code' => [['denominations' => ['bill_999' => 1]], 'denominations'],
            'negative quantity' => [['denominations' => ['bill_1000' => -1]], 'denominations.bill_1000'],
            'fractional quantity' => [['denominations' => ['bill_1000' => 1.5]], 'denominations.bill_1000'],
            'negative check total' => [['counted_check_total' => '-1.00'], 'counted_check_total'],
            'three decimals check total' => [['counted_check_total' => '1.005'], 'counted_check_total'],
            'future business date' => [['business_date' => '2030-08-16'], 'business_date'],
        ];
    }

    public function test_save_creates_the_draft_with_counted_cash(): void
    {
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1, 'coin_0_25' => 3], '250.00')
            ->assertOk()
            ->assertJsonPath('cashier_closeout.status', CashierCloseout::STATUS_DRAFT)
            ->assertJsonPath('cashier_closeout.counted_cash_total', '1000.75')
            ->assertJsonPath('cashier_closeout.counted_check_total', '250.00')
            ->assertJsonPath('cashier_closeout.counted_total', '1250.75');

        $closeout = CashierCloseout::firstOrFail();
        $this->assertSame(self::BUSINESS_DATE, $closeout->business_date->toDateString());
        $this->assertSame(11, $closeout->denominations()->count());
        $this->assertSame(3, $closeout->denominations()->where('denomination', 'coin_0_25')->value('quantity'));
    }

    public function test_save_replaces_the_quantities(): void
    {
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();

        $this->saveCounts($this->cashierToken, ['bill_500' => 2])
            ->assertOk()
            ->assertJsonPath('cashier_closeout.counted_cash_total', '1000.00');

        $closeout = CashierCloseout::firstOrFail();
        $this->assertSame(1, CashierCloseout::count());
        $this->assertSame(11, $closeout->denominations()->count());
        $this->assertSame(0, $closeout->denominations()->where('denomination', 'bill_1000')->value('quantity'));
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('provideBadCounts')]
    public function test_save_counts_rejects_bad_input(array $override, string $errorKey): void
    {
        $payload = ['business_date' => self::BUSINESS_DATE, 'denominations' => ['bill_1000' => 1], 'counted_check_total' => '0.00', ...$override];

        $this->sendAs($this->cashierToken, 'PUT', self::CLOSEOUTS_URL.'/my-day/counts', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$errorKey]);

        $this->assertSame(0, CashierCloseout::count());
    }

    public function test_submit_snapshots_the_expected_totals_and_over_short(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '1000.00');
        $this->saveCounts($this->cashierToken, ['bill_500' => 1, 'bill_200' => 2])->assertOk();

        $this->submitDay($this->cashierToken, 'Short by 100')
            ->assertOk()
            ->assertJsonPath('cashier_closeout.status', CashierCloseout::STATUS_SUBMITTED)
            ->assertJsonPath('cashier_closeout.is_closed', true)
            ->assertJsonPath('cashier_closeout.over_short', '-100.00')
            ->assertJsonPath('cashier_closeout.expected.cash', ['count' => 1, 'total' => '1000.00'])
            ->assertJsonPath('cashier_closeout.remark', 'Short by 100')
            ->assertJsonPath('cashier_closeout.can_edit', false);

        $closeout = CashierCloseout::firstOrFail();
        $this->assertSame('1000.00', $closeout->expected_snapshot['cash']['total']);
        $this->assertSame($closeout->cashier_id, $closeout->submitted_by);
        $this->assertNotNull($closeout->submitted_at);
    }

    public function test_remark_is_required_when_over_or_short(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '1000.00');
        $this->saveCounts($this->cashierToken, ['bill_500' => 1])->assertOk();

        $this->submitDay($this->cashierToken)
            ->assertUnprocessable()
            ->assertJsonPath('errors.remark.0', CashierCloseoutController::REMARK_REQUIRED_MESSAGE);

        $closeout = CashierCloseout::firstOrFail();
        $this->assertSame(CashierCloseout::STATUS_DRAFT, $closeout->status);
        $this->assertNull($closeout->over_short);
    }

    public function test_a_zero_day_needs_no_remark_and_no_saved_counts(): void
    {
        $this->submitDay($this->cashierToken)
            ->assertOk()
            ->assertJsonPath('cashier_closeout.status', CashierCloseout::STATUS_SUBMITTED)
            ->assertJsonPath('cashier_closeout.over_short', '0.00');

        $this->assertSame(1, CashierCloseout::count());
    }

    public function test_submit_recomputes_expected_totals_at_submit_time(): void
    {
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();
        $this->payOnBusinessDay($this->cashierToken, '1000.00');

        $this->submitDay($this->cashierToken)
            ->assertOk()
            ->assertJsonPath('cashier_closeout.over_short', '0.00')
            ->assertJsonPath('cashier_closeout.expected.cash.total', '1000.00');
    }

    public function test_a_closed_closeout_refuses_counts_and_a_second_submit(): void
    {
        $this->submitDay($this->cashierToken)->assertOk();

        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', CashierCloseoutController::NOT_DRAFT_MESSAGE);
        $this->submitDay($this->cashierToken)
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', CashierCloseoutController::NOT_DRAFT_MESSAGE);
    }

    public function test_verify_works_only_from_submitted(): void
    {
        $draftId = $this->saveCounts($this->cashierToken, [])->assertOk()->json('cashier_closeout.id');
        $this->verifyCloseout($this->adminToken, $draftId)
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', CashierCloseoutController::NOT_SUBMITTED_VERIFY_MESSAGE);

        $this->submitDay($this->cashierToken)->assertOk();
        $this->verifyCloseout($this->adminToken, $draftId)
            ->assertOk()
            ->assertJsonPath('cashier_closeout.status', CashierCloseout::STATUS_VERIFIED)
            ->assertJsonPath('cashier_closeout.verified_by.name', User::where('email', 'acting@admin.test')->value('name'));
        $this->verifyCloseout($this->adminToken, $draftId)->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_reopen_works_only_from_submitted(): void
    {
        $closeoutId = $this->saveCounts($this->cashierToken, [])->assertOk()->json('cashier_closeout.id');
        $this->reopenCloseout($this->adminToken, $closeoutId)
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', CashierCloseoutController::NOT_SUBMITTED_REOPEN_MESSAGE);

        $this->submitDay($this->cashierToken)->assertOk();
        $this->reopenCloseout($this->adminToken, $closeoutId, 'Recount')
            ->assertOk()
            ->assertJsonPath('cashier_closeout.status', CashierCloseout::STATUS_DRAFT)
            ->assertJsonPath('cashier_closeout.reopen_reason', 'Recount');
        $closeout = CashierCloseout::findOrFail($closeoutId);
        $this->assertNull($closeout->expected_snapshot);
        $this->assertNull($closeout->over_short);

        $this->submitDay($this->cashierToken)->assertOk();
        $this->verifyCloseout($this->adminToken, $closeoutId)->assertOk();
        $this->reopenCloseout($this->adminToken, $closeoutId)
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', CashierCloseoutController::NOT_SUBMITTED_REOPEN_MESSAGE);
    }

    public function test_reopen_requires_a_reason(): void
    {
        $closeoutId = $this->submitDay($this->cashierToken)->assertOk()->json('cashier_closeout.id');

        $this->sendAs($this->adminToken, 'PUT', self::CLOSEOUTS_URL.'/'.$closeoutId.'/reopen', [])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->reopenCloseout($this->adminToken, $closeoutId, str_repeat('r', 501))->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->assertSame(CashierCloseout::STATUS_SUBMITTED, CashierCloseout::findOrFail($closeoutId)->status);
    }

    public function test_resubmit_after_a_reopen_clears_the_changed_flag(): void
    {
        $closeoutId = $this->submitDay($this->cashierToken)->assertOk()->json('cashier_closeout.id');
        CashierCloseout::findOrFail($closeoutId)->flagChangedAfterClose();
        $this->reopenCloseout($this->adminToken, $closeoutId)->assertOk()->assertJsonPath('cashier_closeout.is_changed_after_close', true);

        $this->submitDay($this->cashierToken)
            ->assertOk()
            ->assertJsonPath('cashier_closeout.is_changed_after_close', false);
    }

    public function test_review_list_filters_and_pages(): void
    {
        $otherCashier = $this->createCashier(['email' => 'other.cashier@school.test']);
        $older = CashierCloseout::factory()->create(['business_date' => '2030-08-10', 'cashier_id' => $otherCashier->id]);
        $newer = CashierCloseout::factory()->submitted()->create(['business_date' => '2030-08-12', 'cashier_id' => $otherCashier->id]);
        $latest = CashierCloseout::factory()->verified()->create(['business_date' => '2030-08-14']);

        $response = $this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL)->assertOk();
        $this->assertSame([$latest->id, $newer->id, $older->id], array_column($response->json('cashier_closeouts'), 'id'));
        $this->assertSame(self::CLOSEOUT_ROW_KEYS, array_keys($response->json('cashier_closeouts.0')));
        $this->assertSame(3, $response->json('meta.total'));

        $this->assertSame([$newer->id], array_column($this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'?status=submitted')->json('cashier_closeouts'), 'id'));
        $this->assertSame([$newer->id, $older->id], array_column($this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'?cashier_id='.$otherCashier->id.'&date_to=2030-08-12')->json('cashier_closeouts'), 'id'));
        $this->assertSame([$newer->id], array_column($this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'?date_from=2030-08-11&date_to=2030-08-13')->json('cashier_closeouts'), 'id'));
        $this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_mine_lists_own_rows_newest_first(): void
    {
        $cashierId = CashierCloseout::factory()->create(['business_date' => '2030-08-10', 'cashier_id' => $this->findCashierId()])->id;
        $newerId = CashierCloseout::factory()->create(['business_date' => '2030-08-12', 'cashier_id' => $this->findCashierId()])->id;
        CashierCloseout::factory()->create(['business_date' => '2030-08-11']);

        $response = $this->sendAs($this->cashierToken, 'GET', self::CLOSEOUTS_URL.'/mine')->assertOk();

        $this->assertSame([$newerId, $cashierId], array_column($response->json('cashier_closeouts'), 'id'));
        $this->assertSame(2, $response->json('meta.total'));
    }

    public function test_show_returns_the_detail_keys_and_404_for_a_missing_closeout(): void
    {
        $closeout = CashierCloseout::factory()->submitted()->create(['business_date' => '2030-08-10']);

        $this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'/'.$closeout->id)->assertOk()->assertJsonPath('cashier_closeout.status', 'submitted');
        $detail = $this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'/'.$closeout->id)->json('cashier_closeout');
        $this->assertSame(self::CLOSEOUT_KEYS, array_keys($detail));
        $this->assertTrue($detail['can_verify']);
        $this->assertTrue($detail['can_reopen']);
        $this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    private function findCashierId(): int
    {
        return User::where('email', self::CASHIER_EMAIL)->value('id');
    }
}
