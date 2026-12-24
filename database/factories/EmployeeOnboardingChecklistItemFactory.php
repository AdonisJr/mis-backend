<?php

namespace Database\Factories;

use App\Models\EmployeeOnboardingChecklist;
use App\Models\EmployeeOnboardingChecklistItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeOnboardingChecklistItem>
 */
class EmployeeOnboardingChecklistItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'checklist_id' => EmployeeOnboardingChecklist::factory(),
            'label' => 'Factory item',
            'kind' => 'task',
            'sort_order' => 1,
        ];
    }
}
