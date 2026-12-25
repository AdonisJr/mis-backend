<?php

namespace Tests\Feature;

use App\Models\ReviewCycleTemplate;
use App\Models\ReviewTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class ReviewTemplateCrudTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    /** @param  list<string>  $weights */
    private function buildPayloadWithWeights(array $weights): array
    {
        $criteria = array_map(fn (string $weight, int $position) => ['description' => 'Criterion '.($position + 1), 'weight' => $weight], $weights, array_keys($weights));

        return $this->buildTemplatePayload(['sections' => [['title' => 'Only section', 'criteria' => $criteria]]]);
    }

    public function test_the_seeded_templates_list_with_sections_and_weights_totalling_100(): void
    {
        $response = $this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL)->assertOk();

        $this->assertSame(['Non-teaching staff review', 'Teaching staff review'], array_column($response->json('review_templates'), 'name'));

        foreach ($response->json('review_templates') as $template) {
            $this->assertSame(self::REVIEW_TEMPLATE_KEYS, array_keys($template));
            $this->assertSame(self::SCALE_LABELS, $template['scale_labels']);
            $this->assertFalse($template['is_frozen']);
            $this->assertSame(self::REVIEW_SECTION_KEYS, array_keys($template['sections'][0]));
            $this->assertSame(self::REVIEW_CRITERION_KEYS, array_keys($template['sections'][0]['criteria'][0]));
            $this->assertSame('100.00', number_format(array_sum(array_column(array_merge(...array_column($template['sections'], 'criteria')), 'weight')), 2, '.', ''));
        }

        $this->assertTrue($response->json('review_templates.1.has_observations'));
        $this->assertFalse($response->json('review_templates.0.has_observations'));
    }

    public function test_creating_a_template_answers_201_with_the_exact_keys(): void
    {
        $response = $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL, $this->buildTemplatePayload())->assertCreated();

        $this->assertSame(self::REVIEW_TEMPLATE_KEYS, array_keys($response->json('review_template')));
        $this->assertSame('Classroom Teachers Review', $response->json('review_template.name'));
        $this->assertTrue($response->json('review_template.is_active'));
        $this->assertSame(['60.00', '40.00'], array_column($response->json('review_template.sections.0.criteria'), 'weight'));
        $this->assertSame([1, 2], array_column($response->json('review_template.sections.0.criteria'), 'sort_order'));
    }

    public function test_weights_totalling_99_99_answer_422_with_the_total(): void
    {
        $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL, $this->buildPayloadWithWeights(['33.33', '33.33', '33.33']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.sections.0', 'The criteria weights must total 100. They total 99.99.');

        $this->assertDatabaseMissing('review_templates', ['name' => 'Classroom Teachers Review']);
    }

    public function test_weights_of_33_33_33_33_and_33_34_are_accepted(): void
    {
        $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL, $this->buildPayloadWithWeights(['33.33', '33.33', '33.34']))->assertCreated();
    }

    public function test_a_weight_of_zero_above_100_or_with_three_decimals_answers_422(): void
    {
        foreach (['0', '100.01', '50.005'] as $badWeight) {
            $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL, $this->buildPayloadWithWeights([$badWeight, '50.00']))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['sections.0.criteria.0.weight']);
        }
    }

    public function test_the_scale_must_hold_five_distinct_labels(): void
    {
        $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL, $this->buildTemplatePayload(['scale_labels' => ['Poor', 'Fair', 'Good', 'Great']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['scale_labels']);
        $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL, $this->buildTemplatePayload(['scale_labels' => ['Poor', 'Fair', 'Good', 'Great', 'good']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['scale_labels.4']);
    }

    public function test_the_name_is_unique_ignoring_case_and_an_update_keeps_its_own_name(): void
    {
        $template = $this->createWeightedTemplate(['100.00']);

        $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL, $this->buildTemplatePayload(['name' => strtoupper($template->name)]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A review template with this name already exists.');
        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id, $this->buildTemplatePayload(['name' => strtoupper($template->name)]))->assertOk();
        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id, $this->buildTemplatePayload(['name' => 'Teaching STAFF review']))
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }

    public function test_an_update_replaces_every_section(): void
    {
        $template = $this->createWeightedTemplate(['50.00', '50.00']);
        $oldSectionId = $template->sections()->value('id');

        $response = $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id, $this->buildTemplatePayload(['name' => 'Renamed review']))->assertOk();

        $this->assertSame('Renamed review', $response->json('review_template.name'));
        $this->assertCount(1, $response->json('review_template.sections'));
        $this->assertSame('Instruction', $response->json('review_template.sections.0.title'));
        $this->assertDatabaseMissing('review_template_sections', ['id' => $oldSectionId]);
        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/999999', $this->buildTemplatePayload(['name' => 'Missing one']))->assertNotFound();
    }

    public function test_the_list_is_ordered_by_name_and_show_answers_404_for_a_missing_id(): void
    {
        $zebra = ReviewTemplate::factory()->withWeights(['100.00'])->create(['name' => 'Zebra review']);
        $alpha = ReviewTemplate::factory()->withWeights(['100.00'])->create(['name' => 'Alpha review']);

        $names = array_column($this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL)->json('review_templates'), 'name');

        $this->assertSame(['Alpha review', 'Non-teaching staff review', 'Teaching staff review', 'Zebra review'], $names);
        $this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL.'/'.$zebra->id)->assertOk()->assertJsonPath('review_template.id', $zebra->id);
        $this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL.'/'.($alpha->id + 1000))->assertNotFound();
    }

    public function test_a_template_can_be_deactivated_and_reactivated(): void
    {
        $template = $this->createWeightedTemplate(['100.00']);

        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id.'/deactivate')->assertOk()->assertJsonPath('review_template.is_active', false);
        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id.'/reactivate')->assertOk()->assertJsonPath('review_template.is_active', true);
        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/999999/deactivate')->assertNotFound();
    }

    public function test_a_template_deletes_with_204_unless_a_cycle_maps_it(): void
    {
        $freeTemplate = $this->createWeightedTemplate(['100.00']);
        $mappedTemplate = $this->createWeightedTemplate(['100.00']);
        ReviewCycleTemplate::factory()->create(['review_template_id' => $mappedTemplate->id]);

        $this->actAsPerformanceHr()->deleteJson(self::REVIEW_TEMPLATES_URL.'/'.$freeTemplate->id)->assertNoContent();
        $this->assertDatabaseMissing('review_templates', ['id' => $freeTemplate->id]);
        $this->actAsPerformanceHr()->deleteJson(self::REVIEW_TEMPLATES_URL.'/'.$mappedTemplate->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.review_template.0', 'The template is mapped in a review cycle and cannot be deleted.');
        $this->assertDatabaseHas('review_templates', ['id' => $mappedTemplate->id]);
    }
}
