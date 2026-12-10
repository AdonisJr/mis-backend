<?php

namespace Tests\Feature;

use App\Http\Controllers\YearEndCloseController;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\YearEndClose;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class YearEndMakerCheckerTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
        $this->seedYearLedger();
        $this->closeAllMonths(2030);
    }

    private function prepareAsAdmin(): void
    {
        $this->sendYearEnd(self::PREPARE_URL, $this->adminToken, ['year' => 2030])->assertOk();
    }

    public function test_the_preparer_cannot_post_their_own_close(): void
    {
        $this->prepareAsAdmin();

        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->adminToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['poster' => YearEndCloseController::SELF_POST_MESSAGE]);

        $this->assertSame(YearEndClose::STATUS_PREPARED, YearEndClose::firstOrFail()->status);
        $this->assertSame(0, JournalEntry::where('source', JournalEntry::SOURCE_YEAR_END_CLOSE)->count());
    }

    public function test_an_accountant_cannot_post(): void
    {
        $this->prepareAsAdmin();

        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->accountantToken, ['year' => 2030])->assertForbidden();

        $this->assertSame(YearEndClose::STATUS_PREPARED, YearEndClose::firstOrFail()->status);
    }

    public function test_another_admin_posts_the_close(): void
    {
        $this->prepareAsAdmin();

        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->secondAdminToken, ['year' => 2030])
            ->assertOk()
            ->assertJsonPath('accounting_year.year_end_close.status', 'posted')
            ->assertJsonPath('accounting_year.year_end_close.posted_by.id', User::where('email', 'second@admin.test')->value('id'));
    }

    public function test_can_post_is_true_only_for_another_admin(): void
    {
        $this->prepareAsAdmin();

        $this->fetchYear($this->adminToken, 2030)->assertJsonPath('accounting_year.year_end_close.can_post', false);
        $this->fetchYear($this->accountantToken, 2030)->assertJsonPath('accounting_year.year_end_close.can_post', false);
        $this->fetchYear($this->secondAdminToken, 2030)->assertJsonPath('accounting_year.year_end_close.can_post', true);
    }

    public function test_posting_twice_is_refused(): void
    {
        $this->prepareAsAdmin();
        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->secondAdminToken, ['year' => 2030])->assertOk();

        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->secondAdminToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(YearEndCloseController::ALREADY_POSTED_MESSAGE_FORMAT, 2030)]);
        $this->assertSame(1, JournalEntry::where('source', JournalEntry::SOURCE_YEAR_END_CLOSE)->count());
    }
}
