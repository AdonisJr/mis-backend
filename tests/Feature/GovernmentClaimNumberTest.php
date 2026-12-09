<?php

namespace Tests\Feature;

use App\Models\GovernmentClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class GovernmentClaimNumberTest extends TestCase
{
    use InteractsWithGovernmentClaims;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentFixtures();
    }

    public function test_claim_numbers_are_sequential(): void
    {
        $first = $this->createClaim([$this->assessGrantee($this->escType)->id]);
        $second = $this->createClaim([$this->assessGrantee($this->escType)->id]);

        $this->assertSame(['GC-000001', 'GC-000002'], [$first['claim_number'], $second['claim_number']]);
    }

    public function test_gc_numbers_stay_gapless_when_a_claim_rolls_back(): void
    {
        $student = $this->assessGrantee($this->escType);
        GovernmentClaim::creating(fn () => throw new RuntimeException('boom'));
        $this->withoutExceptionHandling();

        try {
            $this->postClaim([$student->id]);
            $this->fail('The claim should not have been created.');
        } catch (RuntimeException) {
            $this->assertSame(0, GovernmentClaim::count());
        }

        GovernmentClaim::flushEventListeners();
        $this->withExceptionHandling();
        $this->postClaim([$student->id])->assertCreated()->assertJsonPath('government_claim.claim_number', 'GC-000001');
        $this->assertSame(1, (int) DB::table('receipt_counters')->where('series', 'government_claim')->value('last_number'));
    }

    public function test_refused_claim_consumes_no_number(): void
    {
        $student = $this->assessGrantee($this->escType);
        $ineligible = $this->createEnrolledStudent('JHS');

        $this->postClaim([$student->id, $ineligible->id])->assertUnprocessable();

        $this->assertSame(0, DB::table('receipt_counters')->where('series', 'government_claim')->count());
        $this->postClaim([$student->id])->assertCreated()->assertJsonPath('government_claim.claim_number', 'GC-000001');
    }
}
