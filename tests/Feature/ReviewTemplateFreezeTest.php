<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\ReviewCycleTemplate;
use App\Models\ReviewTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPerformance;
use Tests\TestCase;

class ReviewTemplateFreezeTest extends TestCase
{
    use InteractsWithPerformance;
    use RefreshDatabase;

    private const FROZEN_BODY_PATH = 'errors.review_template.0';

    private const FROZEN_MESSAGE = 'The template is used by review cycles and cannot change. Copy it to make changes.';

    private function createFrozenTemplate(): ReviewTemplate
    {
        $template = $this->createWeightedTemplate(['60.00', '40.00']);
        Employee::factory()->create();
        $this->openCycleFor($template);

        return $template;
    }

    public function test_a_template_is_frozen_once_a_cycle_has_generated_reviews(): void
    {
        $template = $this->createWeightedTemplate(['100.00']);

        $this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id)->assertJsonPath('review_template.is_frozen', false);

        Employee::factory()->create();
        $this->openCycleFor($template);

        $this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id)->assertJsonPath('review_template.is_frozen', true);
        $this->assertSame(
            [true],
            collect($this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL)->json('review_templates'))->where('id', $template->id)->pluck('is_frozen')->all(),
        );
    }

    public function test_updating_a_frozen_template_answers_422_and_changes_nothing(): void
    {
        $template = $this->createFrozenTemplate();

        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id, $this->buildTemplatePayload(['name' => 'Changed name']))
            ->assertUnprocessable()
            ->assertJsonPath(self::FROZEN_BODY_PATH, self::FROZEN_MESSAGE);

        $this->assertSame($template->name, $template->fresh()->name);
        $this->assertSame(2, $template->criteria()->count());
    }

    public function test_deleting_a_frozen_template_answers_422(): void
    {
        $template = $this->createFrozenTemplate();

        $this->actAsPerformanceHr()->deleteJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id)
            ->assertUnprocessable()
            ->assertJsonPath(self::FROZEN_BODY_PATH, self::FROZEN_MESSAGE);
        $this->assertDatabaseHas('review_templates', ['id' => $template->id]);
    }

    public function test_copying_a_frozen_template_makes_an_unfrozen_twin_with_new_ids(): void
    {
        $template = $this->createFrozenTemplate();

        $response = $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id.'/copy', ['name' => 'Copied review'])->assertCreated();
        $copy = $response->json('review_template');
        $source = $this->actAsPerformanceHr()->getJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id)->json('review_template');

        $this->assertSame(self::REVIEW_TEMPLATE_KEYS, array_keys($copy));
        $this->assertFalse($copy['is_frozen']);
        $this->assertTrue($copy['is_active']);
        $this->assertNotSame($source['id'], $copy['id']);
        $this->assertNotSame($source['sections'][0]['id'], $copy['sections'][0]['id']);
        $this->assertNotSame($source['sections'][0]['criteria'][0]['id'], $copy['sections'][0]['criteria'][0]['id']);
        $this->assertSame(
            array_map(fn (array $criterion) => [$criterion['description'], $criterion['weight']], $source['sections'][0]['criteria']),
            array_map(fn (array $criterion) => [$criterion['description'], $criterion['weight']], $copy['sections'][0]['criteria']),
        );
        $this->assertSame($source['scale_labels'], $copy['scale_labels']);
    }

    public function test_copying_with_a_duplicate_name_answers_422(): void
    {
        $template = $this->createWeightedTemplate(['100.00']);

        $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id.'/copy', ['name' => strtolower($template->name)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A review template with this name already exists.');
        $this->actAsPerformanceHr()->postJson(self::REVIEW_TEMPLATES_URL.'/999999/copy', ['name' => 'Another copy'])->assertNotFound();
    }

    public function test_a_frozen_template_can_still_be_deactivated(): void
    {
        $template = $this->createFrozenTemplate();

        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id.'/deactivate')->assertOk()->assertJsonPath('review_template.is_active', false);
        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id.'/reactivate')->assertOk()->assertJsonPath('review_template.is_active', true);
    }

    public function test_a_draft_cycle_map_does_not_freeze_the_template(): void
    {
        $template = $this->createWeightedTemplate(['100.00']);
        ReviewCycleTemplate::factory()->create(['review_template_id' => $template->id]);

        $this->actAsPerformanceHr()->putJson(self::REVIEW_TEMPLATES_URL.'/'.$template->id, $this->buildTemplatePayload(['name' => $template->name]))
            ->assertOk()
            ->assertJsonPath('review_template.is_frozen', false);
    }
}
