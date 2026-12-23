<?php

namespace Tests\Feature;

use App\Http\Requests\StoreTaxExemptionCeilingRequest;
use App\Models\TaxExemptionCeiling;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithYearEndPayroll;
use Tests\TestCase;

class TaxExemptionCeilingTest extends TestCase
{
    use InteractsWithYearEndPayroll;
    use RefreshDatabase;

    private const KEY = TaxExemptionCeiling::KEY_THIRTEENTH_MONTH_AND_OTHER_BENEFITS;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return array<string, mixed> */
    private function buildBody(array $overrides = []): array
    {
        return ['key' => self::KEY, 'amount' => '100000.00', 'effective_from' => '2095-01-01', ...$overrides];
    }

    public function test_the_seeded_ceiling_is_in_force(): void
    {
        $response = $this->actAsHr()->getJson(self::CEILINGS_URL)->assertOk();

        $this->assertSame(['tax_exemption_ceilings'], array_keys($response->json()));
        $this->assertCount(1, $response->json('tax_exemption_ceilings'));
        $this->assertSame(self::CEILING_KEYS, array_keys($response->json('tax_exemption_ceilings.0')));
        $this->assertSame([self::KEY, '90000.00', '2018-01-01', true, null], [
            $response->json('tax_exemption_ceilings.0.key'), $response->json('tax_exemption_ceilings.0.amount'), $response->json('tax_exemption_ceilings.0.effective_from'),
            $response->json('tax_exemption_ceilings.0.is_in_force'), $response->json('tax_exemption_ceilings.0.created_by'),
        ]);
    }

    public function test_a_later_version_is_added_and_the_same_or_an_earlier_date_is_refused(): void
    {
        $created = $this->actAsHr()->postJson(self::CEILINGS_URL, $this->buildBody())->assertCreated();

        $this->assertSame(self::CEILING_KEYS, array_keys($created->json('tax_exemption_ceiling')));
        $created->assertJsonPath('tax_exemption_ceiling.created_by.id', $this->findPreparer()->id)->assertJsonPath('tax_exemption_ceiling.is_in_force', false);
        $message = sprintf(StoreTaxExemptionCeilingRequest::NOT_LATER_MESSAGE, '2095-01-01');
        $this->actAsHr()->postJson(self::CEILINGS_URL, $this->buildBody())->assertUnprocessable()->assertJsonPath('errors.effective_from.0', $message);
        $this->actAsHr()->postJson(self::CEILINGS_URL, $this->buildBody(['effective_from' => '2090-01-01']))->assertUnprocessable()->assertJsonPath('errors.effective_from.0', $message);
        $this->assertSame(['100000.00', '90000.00'], $this->actAsHr()->getJson(self::CEILINGS_URL)->json('tax_exemption_ceilings.*.amount'));
        $this->assertSame('90000.00', (string) TaxExemptionCeiling::findInForce(self::KEY, CarbonImmutable::parse('2091-12-31'))->amount);
        $this->assertSame('100000.00', (string) TaxExemptionCeiling::findInForce(self::KEY, CarbonImmutable::parse('2095-12-31'))->amount);
    }

    public function test_the_body_is_validated(): void
    {
        $this->actAsHr()->postJson(self::CEILINGS_URL, [])->assertUnprocessable()->assertJsonValidationErrors(['key', 'amount', 'effective_from']);
        $this->actAsHr()->postJson(self::CEILINGS_URL, $this->buildBody(['key' => 'unknown_key']))->assertUnprocessable()->assertJsonValidationErrors(['key']);
        $this->actAsHr()->postJson(self::CEILINGS_URL, $this->buildBody(['amount' => '0']))->assertUnprocessable()->assertJsonValidationErrors(['amount']);
        $this->actAsHr()->postJson(self::CEILINGS_URL, $this->buildBody(['amount' => '1.005']))->assertUnprocessable()->assertJsonValidationErrors(['amount']);
        $this->actAsHr()->postJson(self::CEILINGS_URL, $this->buildBody(['effective_from' => '01/01/2095']))->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->assertSame(1, TaxExemptionCeiling::count());
    }

    public function test_the_seed_is_idempotent_and_its_down_keeps_edited_or_extra_rows(): void
    {
        $seed = require glob(database_path('migrations/*_seed_tax_exemption_ceilings.php'))[0];

        $seed->up();
        $this->assertSame(1, TaxExemptionCeiling::count());

        TaxExemptionCeiling::factory()->create(['effective_from' => '2095-01-01']);
        $seed->down();
        $this->assertSame(2, TaxExemptionCeiling::count());

        TaxExemptionCeiling::where('effective_from', '2095-01-01')->delete();
        TaxExemptionCeiling::query()->update(['amount' => '95000.00']);
        $seed->down();
        $this->assertSame(1, TaxExemptionCeiling::count());

        TaxExemptionCeiling::query()->update(['amount' => '90000.00']);
        $seed->down();
        $this->assertSame(0, TaxExemptionCeiling::count());

        $seed->up();
        $this->assertSame(['90000.00', '2018-01-01'], [(string) TaxExemptionCeiling::sole()->amount, TaxExemptionCeiling::sole()->effective_from->toDateString()]);
    }
}
