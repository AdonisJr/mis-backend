<?php

namespace Tests\Feature;

use App\Models\ContributionTiming;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class ContributionTimingTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    public function test_get_returns_the_three_seeded_timings_in_order(): void
    {
        $listResponse = $this->withToken($this->createHrToken())->getJson(self::TIMINGS_URL)->assertOk()->assertJsonCount(3, 'contribution_timings');

        $this->assertSame(self::TIMING_KEYS, array_keys($listResponse->json('contribution_timings.0')));
        $this->assertSame(ContributionTiming::CONTRIBUTIONS, array_column($listResponse->json('contribution_timings'), 'contribution'));
        $this->assertSame(['second', 'second', 'second'], array_column($listResponse->json('contribution_timings'), 'timing'));
    }

    public function test_put_persists_all_three_and_returns_them(): void
    {
        $updateResponse = $this->withToken($this->createHrToken())
            ->putJson(self::TIMINGS_URL, ['sss' => 'first', 'philhealth' => 'split', 'pagibig' => 'second'])
            ->assertOk();

        $this->assertSame(['first', 'split', 'second'], array_column($updateResponse->json('contribution_timings'), 'timing'));
        $this->assertSame(ContributionTiming::CONTRIBUTIONS, array_column($updateResponse->json('contribution_timings'), 'contribution'));
        $this->assertSame('split', ContributionTiming::where('contribution', 'philhealth')->value('timing'));
        $this->assertSame(3, ContributionTiming::count());
    }

    public function test_put_rejects_a_missing_key_and_unknown_timings(): void
    {
        $hrToken = $this->createHrToken();
        $validBody = ['sss' => 'first', 'philhealth' => 'first', 'pagibig' => 'first'];
        $invalidCases = [
            'missing key' => [['sss' => 'first', 'philhealth' => 'first'], 'pagibig'],
            'unknown timing' => [[...$validBody, 'sss' => 'third'], 'sss'],
            'empty timing' => [[...$validBody, 'philhealth' => ''], 'philhealth'],
        ];

        foreach ($invalidCases as $caseName => [$body, $errorKey]) {
            $this->withToken($hrToken)->putJson(self::TIMINGS_URL, $body)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }

        $this->assertSame(['second', 'second', 'second'], ContributionTiming::orderBy('id')->pluck('timing')->all());
    }
}
