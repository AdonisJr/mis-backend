<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeOnboardingChecklist;
use App\Models\HrDocumentType;
use App\Models\OnboardingChecklistTemplate;
use App\Models\OnboardingChecklistTemplateItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class OnboardingTemplateCrudTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildTemplatePayload(array $overrides = []): array
    {
        return [
            'name' => 'Teacher onboarding',
            'items' => [
                ['label' => 'Submit PSA birth certificate', 'kind' => 'document', 'hr_document_type_id' => HrDocumentType::where('name', 'PSA Birth Certificate')->value('id')],
                ['label' => 'Sign contract', 'kind' => 'contract'],
                ['label' => 'Attend orientation', 'kind' => 'orientation'],
            ],
            ...$overrides,
        ];
    }

    public function test_create_returns_201_with_the_items_in_submitted_order_and_the_exact_keys(): void
    {
        $createResponse = $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload())->assertCreated()
            ->assertJsonPath('onboarding_template.name', 'Teacher onboarding')
            ->assertJsonPath('onboarding_template.is_default', false)
            ->assertJsonCount(3, 'onboarding_template.items')
            ->assertJsonPath('onboarding_template.items.0.document_type.name', 'PSA Birth Certificate')
            ->assertJsonPath('onboarding_template.items.1.document_type', null);

        $this->assertSame(self::TEMPLATE_KEYS, array_keys($createResponse->json('onboarding_template')));
        $this->assertSame(self::TEMPLATE_ITEM_KEYS, array_keys($createResponse->json('onboarding_template.items.0')));
        $this->assertSame([1, 2, 3], array_column($createResponse->json('onboarding_template.items'), 'sort_order'));
        $this->assertSame(['document', 'contract', 'orientation'], array_column($createResponse->json('onboarding_template.items'), 'kind'));
    }

    public function test_the_name_must_be_unique_ignoring_case(): void
    {
        OnboardingChecklistTemplate::factory()->create(['name' => 'Teacher Onboarding']);

        $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload(['name' => 'TEACHER onboarding']))
            ->assertUnprocessable()->assertJsonPath('errors.name.0', OnboardingChecklistTemplate::DUPLICATE_NAME_MESSAGE);

        $ownTemplate = OnboardingChecklistTemplate::factory()->create(['name' => 'Other']);
        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/'.$ownTemplate->id, $this->buildTemplatePayload(['name' => 'Teacher Onboarding']))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/'.$ownTemplate->id, $this->buildTemplatePayload(['name' => 'OTHER']))->assertOk();
    }

    public function test_item_validation_covers_the_count_kind_label_and_document_type_rules(): void
    {
        $inactiveType = HrDocumentType::factory()->create(['is_active' => false]);
        $tooMany = array_fill(0, 51, ['label' => 'Task', 'kind' => 'task']);
        $badPayloads = [
            'items' => ['items' => []],
            'items.0.kind' => ['items' => [['label' => 'Task', 'kind' => 'bogus']]],
            'items.0.label' => ['items' => [['label' => str_repeat('a', 151), 'kind' => 'task']]],
            'items.0.hr_document_type_id' => ['items' => [['label' => 'Task', 'kind' => 'task', 'hr_document_type_id' => HrDocumentType::value('id')]]],
        ];

        foreach ($badPayloads as $errorKey => $override) {
            $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload($override))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }

        $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload(['items' => $tooMany]))->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload(['items' => [['label' => 'Doc', 'kind' => 'document', 'hr_document_type_id' => $inactiveType->id]]]))->assertUnprocessable()->assertJsonValidationErrors('items.0.hr_document_type_id');
        $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload(['name' => null]))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload(['items' => array_fill(0, 50, ['label' => 'Task', 'kind' => 'task'])]))->assertCreated();
        $this->assertSame(1, OnboardingChecklistTemplate::count());
    }

    public function test_update_replaces_the_items_and_leaves_an_existing_checklist_unchanged(): void
    {
        $templateId = $this->withToken($this->hrToken)->postJson(self::ONBOARDING_TEMPLATES_URL, $this->buildTemplatePayload())->json('onboarding_template.id');
        $checklist = OnboardingChecklistTemplate::findOrFail($templateId)->instantiateFor(Employee::factory()->create());

        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/'.$templateId, $this->buildTemplatePayload(['name' => 'Renamed', 'items' => [['label' => 'Only task', 'kind' => 'task']]]))->assertOk()
            ->assertJsonPath('onboarding_template.name', 'Renamed')->assertJsonCount(1, 'onboarding_template.items');

        $this->assertSame(1, OnboardingChecklistTemplateItem::count());
        $this->assertSame(['Teacher onboarding', 3], [$checklist->fresh()->template_name, $checklist->items()->count()]);
    }

    public function test_the_list_returns_every_template_by_name(): void
    {
        OnboardingChecklistTemplate::factory()->create(['name' => 'Zeta']);
        $alpha = OnboardingChecklistTemplate::factory()->create(['name' => 'Alpha']);
        OnboardingChecklistTemplateItem::factory()->create(['template_id' => $alpha->id]);

        $listResponse = $this->withToken($this->hrToken)->getJson(self::ONBOARDING_TEMPLATES_URL)->assertOk()->assertJsonCount(2, 'onboarding_templates');

        $this->assertSame(['Alpha', 'Zeta'], array_column($listResponse->json('onboarding_templates'), 'name'));
        $this->assertCount(1, $listResponse->json('onboarding_templates.0.items'));
    }

    public function test_setting_the_default_clears_the_other_default(): void
    {
        $first = OnboardingChecklistTemplate::factory()->asDefault()->create();
        $second = OnboardingChecklistTemplate::factory()->create();

        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/'.$second->id.'/default')->assertOk()->assertJsonPath('onboarding_template.is_default', true);

        $this->assertFalse($first->fresh()->is_default);
        $this->assertSame(1, OnboardingChecklistTemplate::where('is_default', true)->count());
        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/'.$second->id.'/default')->assertOk();
        $this->assertTrue($second->fresh()->is_default);
    }

    public function test_delete_returns_204_and_keeps_the_existing_checklists(): void
    {
        $template = OnboardingChecklistTemplate::factory()->create();
        OnboardingChecklistTemplateItem::factory()->create(['template_id' => $template->id]);
        $checklist = $template->instantiateFor(Employee::factory()->create());

        $this->withToken($this->hrToken)->deleteJson(self::ONBOARDING_TEMPLATES_URL.'/'.$template->id)->assertNoContent();

        $this->assertDatabaseMissing('onboarding_checklist_templates', ['id' => $template->id]);
        $this->assertSame(0, OnboardingChecklistTemplateItem::count());
        $this->assertNull($checklist->fresh()->template_id);
        $this->assertSame(1, EmployeeOnboardingChecklist::count());
        $this->assertSame(1, $checklist->items()->count());
    }

    public function test_unknown_ids_answer_404_after_validation(): void
    {
        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/999999', [])->assertUnprocessable();
        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/999999', $this->buildTemplatePayload())->assertNotFound();
        $this->withToken($this->hrToken)->putJson(self::ONBOARDING_TEMPLATES_URL.'/999999/default')->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson(self::ONBOARDING_TEMPLATES_URL.'/999999')->assertNotFound();
    }

    public function test_deleting_a_document_type_used_by_an_item_nulls_the_link(): void
    {
        $documentType = HrDocumentType::factory()->create();
        $template = OnboardingChecklistTemplate::factory()->create();
        $item = OnboardingChecklistTemplateItem::factory()->create(['template_id' => $template->id, 'kind' => 'document', 'hr_document_type_id' => $documentType->id]);

        $this->withToken($this->hrToken)->deleteJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id)->assertNoContent();

        $this->assertNull($item->fresh()->hr_document_type_id);
        $this->withToken($this->hrToken)->getJson(self::ONBOARDING_TEMPLATES_URL)->assertOk()->assertJsonPath('onboarding_templates.0.items.0.document_type', null);
    }
}
