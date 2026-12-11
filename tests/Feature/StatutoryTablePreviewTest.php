<?php

namespace Tests\Feature;

use App\Http\Requests\PreviewStatutoryContributionsRequest;
use App\Support\PagIbigCalculator;
use App\Support\PhilHealthCalculator;
use App\Support\SssCalculator;
use App\Support\WithholdingTaxCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class StatutoryTablePreviewTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private const PREVIEW_KEYS = ['monthly_basic_salary', 'pay_date', 'frequency', 'sss', 'philhealth', 'pagibig', 'withholding_tax', 'totals'];

    private const SALARY = '25000.00';

    private ?string $previewHrToken = null;

    /**
     * @return array<string, mixed>
     */
    private function fetchPreview(array $body): array
    {
        return $this->withToken($this->previewHrToken ??= $this->createHrToken())->postJson(self::PREVIEW_URL, $body)->assertOk()->json('preview');
    }

    public function test_monthly_preview_matches_the_calculators(): void
    {
        $preview = $this->fetchPreview(['monthly_basic_salary' => self::SALARY]);
        $sss = SssCalculator::forPayDate(today())->calculate(self::SALARY);
        $philHealth = PhilHealthCalculator::forPayDate(today())->calculate(self::SALARY);
        $pagIbig = PagIbigCalculator::forPayDate(today())->calculate(self::SALARY);
        $taxable = (string) BigDecimal::of(self::SALARY)->minus($sss['ee_total'])->minus($philHealth['ee_share'])->minus($pagIbig['ee_share'])->toScale(2);
        $tax = WithholdingTaxCalculator::forPayDate(today())->calculateTax($taxable, 'monthly');

        $this->assertSame(self::PREVIEW_KEYS, array_keys($preview));
        $this->assertSame(['monthly_basic_salary' => self::SALARY, 'pay_date' => today()->toDateString(), 'frequency' => 'monthly'], array_slice($preview, 0, 3));
        $this->assertSame(['version_id', ...array_keys($sss)], array_keys($preview['sss']));
        $this->assertSame(['version_id', 'basis', 'premium', 'ee_share', 'er_share'], array_keys($preview['philhealth']));
        $this->assertSame(['version_id', 'basis', 'ee_share', 'er_share'], array_keys($preview['pagibig']));
        $this->assertSame(['version_id', 'frequency', 'taxable_compensation', 'tax'], array_keys($preview['withholding_tax']));
        $this->assertSame($sss, array_slice($preview['sss'], 1));
        $this->assertSame('625.00', $preview['philhealth']['ee_share']);
        $this->assertSame('200.00', $preview['pagibig']['ee_share']);
        $this->assertSame($taxable, $preview['withholding_tax']['taxable_compensation']);
        $this->assertSame($tax, $preview['withholding_tax']['tax']);
        $this->assertSame(['ee_total', 'er_total'], array_keys($preview['totals']));
        $this->assertSame((string) BigDecimal::of($sss['ee_total'])->plus($philHealth['ee_share'])->plus($pagIbig['ee_share'])->plus($tax)->toScale(2), $preview['totals']['ee_total']);
        $this->assertSame((string) BigDecimal::of($sss['er_total'])->plus($philHealth['er_share'])->plus($pagIbig['er_share'])->toScale(2), $preview['totals']['er_total']);
    }

    public function test_semi_monthly_preview_halves_the_taxable_amount(): void
    {
        $monthlyPreview = $this->fetchPreview(['monthly_basic_salary' => self::SALARY]);
        $semiMonthlyPreview = $this->fetchPreview(['monthly_basic_salary' => self::SALARY, 'frequency' => 'semi_monthly']);
        $expectedTaxable = (string) BigDecimal::of($monthlyPreview['withholding_tax']['taxable_compensation'])->dividedBy(2, 2, RoundingMode::HalfUp);

        $this->assertSame('semi_monthly', $semiMonthlyPreview['frequency']);
        $this->assertSame($expectedTaxable, $semiMonthlyPreview['withholding_tax']['taxable_compensation']);
        $this->assertSame(WithholdingTaxCalculator::forPayDate(today())->calculateTax($expectedTaxable, 'semi_monthly'), $semiMonthlyPreview['withholding_tax']['tax']);
    }

    public function test_preview_rejects_invalid_input(): void
    {
        $hrToken = $this->createHrToken();
        $invalidCases = [
            'missing salary' => [[], 'monthly_basic_salary'],
            'zero salary' => [['monthly_basic_salary' => '0'], 'monthly_basic_salary'],
            'negative salary' => [['monthly_basic_salary' => '-1'], 'monthly_basic_salary'],
            'three decimals' => [['monthly_basic_salary' => '1.005'], 'monthly_basic_salary'],
            'too large' => [['monthly_basic_salary' => '1000000000.00'], 'monthly_basic_salary'],
            'impossible date' => [['monthly_basic_salary' => self::SALARY, 'pay_date' => '2027-02-30'], 'pay_date'],
            'weekly frequency' => [['monthly_basic_salary' => self::SALARY, 'frequency' => 'weekly'], 'frequency'],
        ];

        foreach ($invalidCases as $caseName => [$body, $errorKey]) {
            $this->withToken($hrToken)->postJson(self::PREVIEW_URL, $body)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }
    }

    public function test_preview_without_a_table_in_force_is_refused(): void
    {
        $previewResponse = $this->withToken($this->createHrToken())
            ->postJson(self::PREVIEW_URL, ['monthly_basic_salary' => self::SALARY, 'pay_date' => '2020-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pay_date');

        $this->assertContains(sprintf(PreviewStatutoryContributionsRequest::NO_TABLE_MESSAGE, 'sss'), $previewResponse->json('errors.pay_date'));
        $this->assertCount(4, $previewResponse->json('errors.pay_date'));
    }
}
