<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithDashboard;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class DashboardGovernmentClaimsTest extends TestCase
{
    use InteractsWithDashboard;
    use InteractsWithGovernmentClaims;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentFixtures();
    }

    public function test_government_claims_match_the_receivables_report(): void
    {
        $this->createSubmittedClaim(2);

        $outstandingTotal = $this->fetchReport(['as_of' => self::CLAIM_DATE])->assertOk()->json('government_receivables.totals.outstanding_total');
        $dashboard = $this->fetchDashboard($this->adminToken, 'collections')->assertOk()->json('collections');

        $this->assertSame($outstandingTotal, $dashboard['government_claims_outstanding']);
        $this->assertNotSame('0.00', $outstandingTotal);
    }
}
