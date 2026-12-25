<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // literal values: this migration must insert and remove the same rows even if the ReviewTemplate constants change later
    private const SCALE_LABELS = ['Poor', 'Fair', 'Satisfactory', 'Very satisfactory', 'Outstanding'];

    private const SEED_TEMPLATES = [
        [
            'name' => 'Teaching staff review',
            'applies_to' => 'Teaching staff',
            'has_observations' => true,
            'sections' => [
                'Teaching performance' => [['Instruction', '30.00'], ['Classroom management', '25.00'], ['Assessment of learning', '25.00']],
                'Professional conduct' => [['Professionalism', '20.00']],
            ],
        ],
        [
            'name' => 'Non-teaching staff review',
            'applies_to' => 'Non-teaching staff',
            'has_observations' => false,
            'sections' => [
                'Job performance' => [['Job knowledge', '25.00'], ['Quality of work', '30.00'], ['Reliability', '25.00']],
                'Work relations' => [['Teamwork', '20.00']],
            ],
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::SEED_TEMPLATES as $seedTemplate) {
            if ($this->findTemplateId($seedTemplate['name']) !== null) {
                continue;
            }

            $this->insertTemplate($seedTemplate);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::SEED_TEMPLATES as $seedTemplate) {
            $this->deleteIfUnused($seedTemplate['name']);
        }
    }

    private function findTemplateId(string $name): ?int
    {
        return DB::table('review_templates')->whereRaw('LOWER(name) = LOWER(?)', [$name])->value('id');
    }

    /** @param array<string, mixed> $seedTemplate */
    private function insertTemplate(array $seedTemplate): void
    {
        $insertedAt = now();
        $templateId = DB::table('review_templates')->insertGetId([
            'name' => $seedTemplate['name'],
            'applies_to' => $seedTemplate['applies_to'],
            'scale_labels' => json_encode(self::SCALE_LABELS),
            'has_observations' => $seedTemplate['has_observations'],
            'is_active' => true,
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ]);
        $sectionOrder = 1;

        foreach ($seedTemplate['sections'] as $title => $criteria) {
            $this->insertSection($templateId, $title, $sectionOrder++, $criteria);
        }
    }

    /** @param list<array{0: string, 1: string}> $criteria */
    private function insertSection(int $templateId, string $title, int $sortOrder, array $criteria): void
    {
        $insertedAt = now();
        $sectionId = DB::table('review_template_sections')->insertGetId([
            'review_template_id' => $templateId,
            'title' => $title,
            'sort_order' => $sortOrder,
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ]);

        foreach ($criteria as $criterionOrder => [$description, $weight]) {
            DB::table('review_template_criteria')->insert([
                'review_template_section_id' => $sectionId,
                'description' => $description,
                'weight' => $weight,
                'sort_order' => $criterionOrder + 1,
                'created_at' => $insertedAt,
                'updated_at' => $insertedAt,
            ]);
        }
    }

    private function deleteIfUnused(string $name): void
    {
        $templateId = $this->findTemplateId($name);

        if ($templateId === null) {
            return;
        }

        $isUsed = DB::table('performance_reviews')->where('review_template_id', $templateId)->exists()
            || DB::table('review_cycle_templates')->where('review_template_id', $templateId)->exists();

        if ($isUsed) {
            return;
        }

        DB::table('review_templates')->where('id', $templateId)->delete();
    }
};
